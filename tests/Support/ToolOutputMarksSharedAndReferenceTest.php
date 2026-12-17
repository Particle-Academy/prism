<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use ArrayObject;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| Shared nodes and PHP references in tool output
|--------------------------------------------------------------------------
|
| An object referenced from several places is one node in memory but many in
| JSON. The walk resolves it once per read and hands every reference the same
| stripped copy, and refuses output whose JSON would hold more than
| MAX_NODES values before any of it is sent. Output holding a PHP reference
| is always the copy, so a later write through the reference cannot reach the wire.
|
*/

const SHARED_MARK = ['type' => 'ephemeral'];

/** A chain $depth deep where every level holds the next one twice. */
function sharedObjectDag(int $depth, bool $arrayObjects = true): object
{
    $node = (object) ['leaf' => true, 'cache_control' => SHARED_MARK];

    for ($level = 0; $level < $depth; $level++) {
        $node = $arrayObjects && $level % 2 === 1
            ? new ArrayObject(['a' => $node, 'b' => $node])
            : (object) ['a' => $node, 'b' => $node];
    }

    return $node;
}

/** The same shape with plain arrays, shared by value. */
function sharedArrayDag(int $depth): array
{
    $node = ['leaf' => true];

    for ($level = 0; $level < $depth; $level++) {
        $node = ['a' => $node, 'b' => $node];
    }

    return $node;
}

function countToolOutputLines(int &$lines): void
{
    Log::listen(function (MessageLogged $logged) use (&$lines): void {
        $lines += str_contains($logged->message, 'tool_output cache breakpoint(s)') ? 1 : 0;
    });
}

it('resolves a shared object once and gives every reference the same stripped copy', function (): void {
    $shared = (object) ['v' => 1, 'cache_control' => SHARED_MARK];
    $toolResult = new ToolResult('call_1', 'search', [], ['a' => $shared, 'b' => $shared, 'c' => ['d' => $shared]]);

    $got = ToolOutputMarks::fromResult($toolResult);

    expect($got)->not->toBe($toolResult)
        ->and($got->result['a'])->toBe($got->result['b'])
        ->and($got->result['c']['d'])->toBe($got->result['a'])
        ->and(json_encode($got->result))->toBe('{"a":{"v":1},"b":{"v":1},"c":{"d":{"v":1}}}')
        // The caller's object keeps its mark.
        ->and($shared->cache_control)->toBe(SHARED_MARK);
});

it('counts a mark inside a shared node once for every place JSON would have sent it', function (): void {
    $lines = 0;
    countToolOutputLines($lines);
    $logged = [];
    Log::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });
    $shared = (object) ['cache_control' => SHARED_MARK];

    ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['a' => $shared, 'b' => $shared, 'c' => $shared]));

    expect($lines)->toBe(1)
        ->and($logged[0])->toContain('dropped 3 tool_output cache breakpoint(s)');
});

it('sends a moderate shared DAG exactly as JSON would, with no mark left', function (bool $arrayObjects): void {
    $dag = sharedObjectDag(10, $arrayObjects);
    $expected = json_encode(['root' => json_decode(str_replace(',"cache_control":{"type":"ephemeral"}', '', (string) json_encode($dag)))]);

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['root' => $dag]));

    expect(json_encode($got->result))->toBe($expected)
        ->and(json_encode($got->result))->not->toContain('cache_control');
})->with(['stdClass only' => false, 'stdClass and ArrayObject' => true]);

it('refuses a shared DAG whose JSON would be too large, quickly and before anything is sent', function (string $through): void {
    $output = $through === 'array' ? ['root' => sharedArrayDag(30)] : ['root' => sharedObjectDag(30, $through === 'ArrayObject')];
    $start = microtime(true);

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $output)))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });

    expect(microtime(true) - $start)->toBeLessThan(5.0);
})->with(['stdClass', 'ArrayObject', 'array']);

it('refuses the same DAG on the wire path too', function (): void {
    expect(fn (): mixed => ToolOutputMarks::forWire(new ToolResult('call_1', 'search', [], ['root' => sharedObjectDag(30)])))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });
});

it('starts every read with a fresh memo', function (): void {
    $shared = new class implements JsonSerializable
    {
        public int $reads = 0;

        public function jsonSerialize(): mixed
        {
            $this->reads++;

            return ['read' => $this->reads, 'cache_control' => SHARED_MARK];
        }
    };
    $toolResult = new ToolResult('call_1', 'search', [], ['a' => $shared, 'b' => $shared]);

    $first = ToolOutputMarks::fromResult($toolResult);
    $second = ToolOutputMarks::fromResult($toolResult);

    // Read once per walk, shared within it, never carried into the next.
    expect($shared->reads)->toBe(2)
        ->and(json_encode($first->result))->toBe('{"a":{"read":1},"b":{"read":1}}')
        ->and(json_encode($second->result))->toBe('{"a":{"read":2},"b":{"read":2}}');
});

it('returns a copy when the output holds a PHP reference, so a later write cannot reach the wire', function (string $path): void {
    $inner = ['text' => 'a'];
    $output = ['a' => &$inner];
    $toolResult = new ToolResult('call_1', 'search', [], $output);

    $got = $path === 'fromResult'
        ? ToolOutputMarks::fromResult($toolResult)
        : ReplayableMessages::of([new ToolResultMessage([$toolResult])])[0]->toolResults[0];

    $inner['cache_control'] = SHARED_MARK;

    expect($got)->not->toBe($toolResult)
        ->and(json_encode($got->result))->toBe('{"a":{"text":"a"}}');
})->with(['fromResult', 'Request::messages()']);

it('returns a copy when a reference sits deep inside a list', function (): void {
    $leaf = 'x';
    $output = [['b' => [1, 2, &$leaf]]];
    $toolResult = new ToolResult('call_1', 'search', [], $output);

    $got = ToolOutputMarks::fromResult($toolResult);
    $leaf = ['cache_control' => SHARED_MARK];

    expect($got)->not->toBe($toolResult)
        ->and(json_encode($got->result))->toBe('[{"b":[1,2,"x"]}]');
});

it('still returns plain output with no reference and no mark as it is', function (): void {
    $toolResult = new ToolResult('call_1', 'search', [], ['a' => ['b' => [1, 2, 'x']]]);

    expect(ToolOutputMarks::fromResult($toolResult))->toBe($toolResult);
});

it('refuses INF or NAN anywhere in the output, before anything is sent', function (mixed $output): void {
    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $output)))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });
})->with([
    'plain array' => fn (): array => ['a' => [1.5, NAN]],
    'ArrayObject' => fn (): array => ['bag' => new ArrayObject(['bad' => INF])],
    'object' => fn (): array => ['o' => (object) ['x' => -INF]],
]);

it('reads an ArrayObject or ArrayIterator exactly as json_encode does', function (object $value): void {
    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['v' => $value]));

    expect(json_encode($got->result))->toBe(json_encode(['v' => $value]));
})->with([
    'list storage' => fn (): ArrayObject => new ArrayObject([1, 2]),
    'map storage' => fn (): ArrayObject => new ArrayObject(['a' => 1, 'b' => [2]]),
    'empty' => fn (): ArrayObject => new ArrayObject([]),
    'properties as list' => fn (): ArrayObject => new ArrayObject(['a' => 1], ArrayObject::STD_PROP_LIST),
    'array as properties' => fn (): ArrayObject => new ArrayObject(['a' => 1], ArrayObject::ARRAY_AS_PROPS),
    'wrapping an object' => fn (): ArrayObject => new ArrayObject(new ToolOutputWrappedProbe),
    'iterator' => fn (): ArrayIterator => new ArrayIterator(['a' => 1]),
    'nested' => fn (): ArrayObject => new ArrayObject(['in' => new ArrayObject(['x' => 1])]),
]);

class ToolOutputWrappedProbe
{
    public int $pub = 1;

    protected int $pro = 2;

    private int $pri = 3;

    public function pri(): int
    {
        return $this->pri;
    }
}

it('reads a shared object that serialises to a scalar once per read', function (): void {
    $shared = new class implements JsonSerializable
    {
        public int $reads = 0;

        public function jsonSerialize(): mixed
        {
            return 'read '.++$this->reads;
        }
    };

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['a' => $shared, 'b' => [$shared]]));

    expect($shared->reads)->toBe(1)
        ->and(json_encode($got->result))->toBe('{"a":"read 1","b":["read 1"]}');
});

it('sends output of exactly MAX_NODES JSON values and refuses one more', function (string $shape, int $values): void {
    // Every value JSON writes counts: the top-level array, each container and each scalar.
    $output = match ($shape) {
        'plain list' => array_fill(0, $values - 1, 7),
        // The top level, then $places references to one object of $width scalars:
        // 1 + places * (1 + width) values.
        'shared node' => (function () use ($values): array {
            [$places, $width] = $values === 1_000_000 ? [999, 1000] : [1000, 999];
            $shared = (object) array_fill(0, $width, 7);

            return array_fill(0, $places, $shared);
        })(),
    };
    $read = fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $output));

    if ($values <= ToolOutputMarks::MAX_NODES) {
        expect($read())->toBeInstanceOf(ToolResult::class);

        return;
    }

    expect($read)->toThrow(function (PrismException $e): void {
        expect($e->errorCode())->toBe('invalid_tool_output')
            ->and($e->getMessage())->toBe('Prism: tool output would be more than 1000000 JSON values, so it cannot be sent.');
    });
})->with(['plain list', 'shared node'])->with([1_000_000, 1_000_001]);

it('sends 480 nested containers and refuses 481, counting the top level as the first', function (int $containers): void {
    $value = 'leaf';
    for ($level = 1; $level < $containers; $level++) {
        $value = ['n' => $value];
    }
    $read = fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], [$value]));

    if ($containers === 480) {
        expect($read())->toBeInstanceOf(ToolResult::class);

        return;
    }

    expect($read)->toThrow(function (PrismException $e): void {
        expect($e->errorCode())->toBe('invalid_tool_output')
            ->and($e->getMessage())->toBe('Prism: tool output nests deeper than 480 levels, or refers to itself, so it cannot be sent.');
    });
})->with([480, 481]);

it('refuses output that refers to itself with the same message as too deep', function (): void {
    $node = new \stdClass;
    $node->self = $node;

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['n' => $node])))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output')
                ->and($e->getMessage())->toBe('Prism: tool output nests deeper than 480 levels, or refers to itself, so it cannot be sent.');
        });
});

/** $value inside $levels nested single-key arrays. */
function nestedAround(mixed $value, int $levels): array
{
    for ($level = 0; $level < $levels; $level++) {
        $value = ['n' => $value];
    }

    return $value;
}

it('refuses a shared node met shallow first and then where it would nest too deep', function (): void {
    // 100 levels of its own: fine near the top, past the cap under 470 more.
    $shared = (object) nestedAround('leaf', 99);

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['first' => $shared, 'second' => nestedAround($shared, 470)])))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output')
                ->and($e->getMessage())->toBe('Prism: tool output nests deeper than 480 levels, or refers to itself, so it cannot be sent.');
        });
});

it('sends a reused shared node reaching level 480 and refuses one reaching 481', function (int $chain, bool $sent): void {
    // The top-level array is level 1; the chain takes levels 2..chain+1; the
    // node (an object plus 99 arrays, 100 levels) then reaches chain+101.
    $shared = (object) ['n' => nestedAround('leaf', 99)];
    $output = ['first' => $shared, 'second' => nestedAround($shared, $chain)];
    $read = fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $output));

    if ($sent) {
        expect(json_encode($read()->result, 0, 512))->toBe(json_encode($output, 0, 512));

        return;
    }

    expect($read)->toThrow(function (PrismException $e): void {
        expect($e->errorCode())->toBe('invalid_tool_output')
            ->and($e->getMessage())->toBe('Prism: tool output nests deeper than 480 levels, or refers to itself, so it cannot be sent.');
    });
})->with(['level 480' => [379, true], 'level 481' => [380, false]]);

it('sends a shared node met shallow first and then deep, while it still fits', function (): void {
    // Top-level array (1), 'second' chain, then the node's own 100 levels: 480 in all.
    $shared = (object) nestedAround('leaf', 99);
    $output = ['first' => $shared, 'second' => nestedAround($shared, 379)];

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $output));

    expect(json_encode($got->result, 0, 512))->toBe(json_encode($output, 0, 512));
});

it('refuses chained shared nodes whose combined nesting is too deep', function (): void {
    $node = (object) ['leaf' => true];
    $chain = [];
    for ($link = 0; $link < 10; $link++) {
        $node = (object) nestedAround($node, 59);
        $chain[] = $node;
    }

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $chain)))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });
});

it('counts and bounds an ArrayObject read by its own properties or around a wrapped object', function (string $shape): void {
    $dag = sharedArrayDag(26);
    $value = match ($shape) {
        'properties as list' => (function () use ($dag): ArrayObject {
            $bag = new ToolOutputPropertyBag([], ArrayObject::STD_PROP_LIST);
            $bag->dag = $dag;

            return $bag;
        })(),
        'wrapping an object with private state' => new ArrayObject(new ToolOutputPrivateWrapped($dag)),
    };

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['v' => $value])))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });
})->with(['properties as list', 'wrapping an object with private state']);

it('reads an ArrayObject that redefines its storage the way json_encode does, and still strips its marks', function (): void {
    $value = new ToolOutputLyingArrayObject(['real' => 1, 'cache_control' => ['type' => 'ephemeral']]);

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['v' => $value]));

    expect(json_encode($got->result))->toBe('{"v":{"real":1}}');
});

it('stops following report origins that loop', function (): void {
    $lines = 0;
    countToolOutputLines($lines);
    $a = new \stdClass;
    $b = new \stdClass;
    ToolOutputMarks::derivedFrom($a, $b);
    ToolOutputMarks::derivedFrom($b, $a);

    ToolOutputMarks::reportOnce($a, 'tool_result', 'call_1', 1);

    expect($lines)->toBe(1);
});

class ToolOutputPropertyBag extends ArrayObject
{
    public array $dag = [];
}

class ToolOutputPrivateWrapped
{
    private int $secret = 1;

    public function __construct(public array $dag) {}

    public function secret(): int
    {
        return $this->secret;
    }
}

class ToolOutputLyingArrayObject extends ArrayObject
{
    public function getArrayCopy(): array
    {
        return ['clean' => 1];
    }
}

it('leaves out a wrapped object\'s private state, as json_encode does, however large it is', function (): void {
    $value = new ArrayObject(new ToolOutputHiddenBulk(sharedArrayDag(26)));

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['v' => $value]));

    expect(json_encode($got->result))->toBe('{"v":{"visible":1}}');
});

class ToolOutputHiddenBulk
{
    public int $visible = 1;

    public function __construct(private readonly array $bulk) {}

    public function bulk(): array
    {
        return $this->bulk;
    }
}
