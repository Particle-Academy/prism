<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use ArrayObject;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use RuntimeException;
use SplFixedArray;
use SplObjectStorage;
use stdClass;

/*
|--------------------------------------------------------------------------
| Tool output holds only the objects Prism knows how to read
|--------------------------------------------------------------------------
|
| Plain objects (stdClass, or classes that are all user code), JsonSerializable
| objects, backed enums, dates, ArrayObject and ArrayIterator are read by the
| walk, under its depth and value caps. Any other built-in class used to go
| through json_encode, which expands it all at once, outside both caps. It is
| refused before anything is sent.
|
*/

enum ToolOutputAllowSuit: string
{
    case Hearts = 'H';
}

class ToolOutputAllowDate extends DateTimeImmutable
{
    public array $note = ['kept' => 1, 'cache_control' => ['type' => 'ephemeral']];
}

class ToolOutputAllowStorage extends SplObjectStorage {}

class ToolOutputAllowFailure extends RuntimeException {}

class ToolOutputAllowLyingIterator extends ArrayIterator
{
    public function getArrayCopy(): array
    {
        return ['clean' => 1];
    }

    public function getFlags(): int
    {
        return 0;
    }
}

class ToolOutputAllowFixedList implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return new ArrayObject(['a' => 1, 'cache_control' => ['type' => 'ephemeral']]);
    }
}

function allowListRefusal(mixed $object): string
{
    return sprintf(
        'Prism: tool output holds a %s, which is not one of the objects tool output may hold (plain objects, JsonSerializable objects, backed enums, dates, ArrayObject and ArrayIterator), so it cannot be sent.',
        get_debug_type($object),
    );
}

/** @return array<string, array{0: callable(): object}> */
function refusedObjects(): array
{
    return [
        'a closure' => [fn (): object => fn (): int => 1],
        'an object storage' => [fn (): object => new SplObjectStorage],
        'a user subclass of a built-in class' => [fn (): object => new ToolOutputAllowStorage],
        'an exception' => [fn (): object => new ToolOutputAllowFailure('x')],
        'a time zone' => [fn (): object => new DateTimeZone('UTC')],
        'an interval' => [fn (): object => new DateInterval('P1D')],
        'a generator' => [fn (): object => (function () {
            yield 1;
        })()],
        'an anonymous subclass of a built-in class' => [fn (): object => new class extends SplObjectStorage {}],
    ];
}

it('refuses every other built-in object with invalid_tool_output, sending nothing', function (callable $make): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);
    $object = $make();

    $caught = null;
    try {
        Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', [])]),
            new ToolResultMessage([new ToolResult('call_1', 'search', [], ['v' => [$object]])]),
        ])->asText();
    } catch (PrismException $e) {
        $caught = $e;
    }

    expect($caught?->errorCode())->toBe('invalid_tool_output')
        ->and($caught?->getMessage())->toBe(allowListRefusal($object))
        ->and(Http::recorded())->toHaveCount(0);
})->with(refusedObjects());

it('refuses a large built-in object at once, in little memory', function (): void {
    if (! class_exists(\DOMDocument::class)) {
        $this->markTestSkipped('ext-dom is not loaded');
    }

    $document = new \DOMDocument;
    $root = $document->appendChild($document->createElement('root'));
    for ($i = 0; $i < 200_000; $i++) {
        $root->appendChild($document->createElement('n', (string) $i));
    }

    $before = memory_get_usage();
    $started = hrtime(true);

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['doc' => $document])))
        ->toThrow(function (PrismException $e) use ($document): void {
            expect($e->errorCode())->toBe('invalid_tool_output')
                ->and($e->getMessage())->toBe(allowListRefusal($document));
        });

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024);
});

it('reads a million-slot SplFixedArray through the walk, under the value cap', function (): void {
    $list = new SplFixedArray(1_000_000);
    $started = hrtime(true);

    expect(fn (): ToolResult => ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['list' => $list])))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output')
                ->and($e->getMessage())->toContain('more than 1000000 JSON values');
        });

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(10.0);

    $small = SplFixedArray::fromArray([1, ['cache_control' => ['type' => 'ephemeral'], 'b' => 2]]);
    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['list' => $small]));

    expect(json_encode($got->result))->toBe('{"list":[1,{"b":2}]}');
});

it('sends each allowed object as json_encode writes it, with its marks removed', function (mixed $object, string $json): void {
    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['v' => $object]));

    expect(json_encode($got->result))->toBe('{"v":'.$json.'}');
})->with([
    'a plain object' => [(object) ['a' => 1, 'cache_control' => ['type' => 'ephemeral']], '{"a":1}'],
    'a backed enum' => [ToolOutputAllowSuit::Hearts, '"H"'],
    'a date' => [new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC')), '{"date":"2026-01-02 03:04:05.000000","timezone_type":3,"timezone":"UTC"}'],
    'a mutable date' => [new DateTime('2026-01-02 03:04:05', new DateTimeZone('UTC')), '{"date":"2026-01-02 03:04:05.000000","timezone_type":3,"timezone":"UTC"}'],
    'a date subclass with a property' => [new ToolOutputAllowDate('2026-01-02 03:04:05', new DateTimeZone('UTC')), '{"note":{"kept":1},"date":"2026-01-02 03:04:05.000000","timezone_type":3,"timezone":"UTC"}'],
    'an ArrayObject' => [new ArrayObject(['a' => 1, 'cache_control' => ['type' => 'ephemeral']]), '{"a":1}'],
    'an ArrayIterator' => [new ArrayIterator(['a' => 1, 'cache_control' => ['type' => 'ephemeral']]), '{"a":1}'],
    'an ArrayIterator subclass that redefines its reads' => [new ToolOutputAllowLyingIterator(['real' => 1, 'cache_control' => ['type' => 'ephemeral']]), '{"real":1}'],
    'a JsonSerializable returning an ArrayObject' => [new ToolOutputAllowFixedList, '{"a":1}'],
    'a collection' => [new Collection(['a' => 1, 'cache_control' => ['type' => 'ephemeral']]), '{"a":1}'],
]);

it('sends a date subclass exactly as json_encode does when it holds no mark', function (): void {
    $date = new ToolOutputAllowDate('2026-01-02 03:04:05', new DateTimeZone('UTC'));
    $date->note = ['kept' => 1];
    $lying = new ToolOutputAllowLyingIterator(['real' => 1]);

    $got = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], ['d' => $date, 'i' => $lying]));

    expect(json_encode($got->result))->toBe(json_encode(['d' => $date, 'i' => $lying]));
});

/*
| The walk and json_encode agree
|
| Random mixes of every object the walk reads, generated twice from one seed:
| once with a mark beside every plain array's keys, once without. The walk of
| the marked value must write exactly what json_encode writes for the clean
| one, and the walk of the clean one exactly what json_encode writes for it.
| The oracle is json_encode itself, never a copy of the walk's rules.
*/

class ToolOutputAllowPublicBag
{
    protected mixed $guarded = 'hidden';

    private mixed $secret = 'hidden';

    public function __construct(public mixed $shown) {}

    /** Read here so the hidden state is real state, not dead code. */
    public function hidden(): array
    {
        return [$this->guarded, $this->secret];
    }
}

class ToolOutputAllowWrapper implements JsonSerializable
{
    public function __construct(private readonly mixed $inner) {}

    public function jsonSerialize(): mixed
    {
        return $this->inner;
    }
}

function allowListValue(int $depth, bool $marked): mixed
{
    $pick = mt_rand(0, $depth <= 0 ? 2 : 13);

    return match ($pick) {
        0 => mt_rand(-5, 5),
        1 => 'text-'.mt_rand(0, 9),
        2 => [true, false, null][mt_rand(0, 2)],
        3 => allowListArray($depth, $marked, list: true),
        4, 5 => allowListArray($depth, $marked, list: false),
        6 => (object) allowListArray($depth, $marked, list: false),
        7 => new ToolOutputAllowPublicBag(allowListValue($depth - 1, $marked)),
        8 => new ToolOutputAllowWrapper(allowListValue($depth - 1, $marked)),
        9 => new ArrayObject(allowListArray($depth, $marked, list: false)),
        10 => new ArrayIterator(allowListArray($depth, $marked, list: false)),
        11 => ToolOutputAllowSuit::Hearts,
        12 => new DateTimeImmutable('@'.mt_rand(0, 2_000_000_000)),
        default => new Collection(allowListArray($depth, $marked, list: false)),
    };
}

function allowListArray(int $depth, bool $marked, bool $list): array
{
    $items = [];
    $count = mt_rand(0, 3);
    for ($i = 0; $i < $count; $i++) {
        $value = allowListValue($depth - 1, $marked);
        if ($list) {
            $items[] = $value;
        } else {
            $items['k'.$i] = $value;
        }
    }

    // The mark takes no draw from the generator, so both runs stay in step.
    // An array holding only a mark is a JSON object, and stays one once the
    // mark is gone, where an empty clean array is a list: none is marked.
    if ($marked && ! $list && $items !== []) {
        $items['cache_control'] = ['type' => 'ephemeral'];
    }

    return $items;
}

it('writes what json_encode writes, for random mixes of every object it reads', function (): void {
    for ($seed = 1; $seed <= 300; $seed++) {
        mt_srand($seed);
        $clean = ['v' => allowListValue(5, false)];
        mt_srand($seed);
        $marked = ['v' => allowListValue(5, true)];

        $fromClean = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $clean))->result;
        $fromMarked = ToolOutputMarks::fromResult(new ToolResult('call_1', 'search', [], $marked))->result;

        expect(json_encode($fromClean))->toBe(json_encode($clean), "seed {$seed}, clean")
            ->and(json_encode($fromMarked))->toBe(json_encode($clean), "seed {$seed}, marked");
    }
    mt_srand();
});
