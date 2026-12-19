<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMap;
use Prism\Prism\Providers\Anthropic\Support\CacheBreakpointBudget;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as OpenAIMap;
use Prism\Prism\Providers\Replicate\Maps\MessageMap as ReplicateMap;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| Where a cache mark may not come from
|--------------------------------------------------------------------------
|
| A provider tool result replayed from a stored turn is tool output: every
| mark inside it goes, whatever its kind of server result. A client
| tool_result is never part of an assistant turn and is refused. A case variant
| of `cache_control` is refused on a replayed object and stripped from tool
| output. Tool output is read once per request, and what is reported is what
| is sent. Output JSON cannot encode is refused on every provider.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    Http::preventStrayRequests();
});

const BOUNDARY_MARK = ['type' => 'ephemeral'];

function boundaryRefusal(callable $fn): ?string
{
    try {
        $fn();
    } catch (PrismException $e) {
        return $e->errorCode();
    }

    return null;
}

/** @param  array<string, mixed>  $additional */
function boundaryMap(array $additional, array $toolCalls = [], array $results = []): array
{
    return AnthropicMap::mapWithDerivedMarks(
        [new UserMessage('hi'), new AssistantMessage('', $toolCalls, $additional), ...($results === [] ? [] : [new ToolResultMessage($results)])],
        [],
        'claude-sonnet-5-5',
    );
}

it('refuses a plain tool_result block replayed in an assistant turn', function (): void {
    $use = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 's', 'input' => ['q' => 'a', 'cache_control' => BOUNDARY_MARK]];
    $result = ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => [['type' => 'text', 'text' => 'x', 'cache_control' => BOUNDARY_MARK]]];

    expect(boundaryRefusal(fn (): array => boundaryMap(['content_blocks' => [$use, $result]])))
        ->toBe('unreplayable_stored_content');
});

it('strips every mark inside a provider tool result whatever its kind, and leaves tool call input as stored', function (): void {
    // A stored provider tool call holds its input as the JSON text it arrived as.
    $call = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'odd', 'input' => '{"u":"v","cache_control":{"type":"ephemeral"}}'];
    $result = ['type' => 'odd_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
        ['type' => 'text', 'text' => 'x', 'cache_control' => BOUNDARY_MARK],
        ['type' => 'meta', 'meta' => ['cache_control' => BOUNDARY_MARK, 'k' => 1]],
    ]];

    [$mapped, , $dropped] = boundaryMap(['provider_tool_calls' => [$call], 'provider_tool_results' => [$result]]);
    $sent = $mapped[1]['content'];

    expect(json_encode($sent[0]['input']))->toBe('{"u":"v","cache_control":{"type":"ephemeral"}}')
        ->and(json_encode($sent[1]))->not->toContain('cache_control')
        ->and($sent[1]['content'][1]['meta'])->toBe(['k' => 1])
        ->and($dropped)->toHaveCount(2)
        // Stored as a provider tool result, an entry must be a server result.
        ->and(boundaryRefusal(fn (): array => boundaryMap(['provider_tool_calls' => [$call], 'provider_tool_results' => [[...$result, 'type' => 'odd_result']]])))
        ->toBe('unreplayable_stored_content');
});

it('strips every mark inside a stored content block that answers a call, whatever its type', function (): void {
    $call = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'odd', 'input' => ['cache_control' => BOUNDARY_MARK]];
    $result = ['type' => 'odd_result', 'tool_use_id' => 'srvtoolu_1', 'content' => ['meta' => ['cache_control' => BOUNDARY_MARK]]];

    [$mapped, , $dropped] = boundaryMap(['content_blocks' => [$call, $result]]);

    expect($mapped[1]['content'][0]['input'])->toBe(['cache_control' => BOUNDARY_MARK])
        ->and(json_encode($mapped[1]['content'][1]))->not->toContain('cache_control')
        ->and($dropped)->toHaveCount(1);
});

it('removes only the block-level mark from a replayed block that is not a tool result', function (): void {
    $block = ['type' => 'odd', 'data' => ['cache_control' => BOUNDARY_MARK], 'cache_control' => BOUNDARY_MARK];

    [$mapped] = boundaryMap(['content_blocks' => [$block]]);

    expect($mapped[1]['content'][0])->toBe(['type' => 'odd', 'data' => ['cache_control' => BOUNDARY_MARK]]);
});

it('refuses a replayed object holding a case variant of cache_control', function (string $key): void {
    expect(boundaryRefusal(fn (): array => boundaryMap(['content_blocks' => [['type' => 'text', 'text' => 'x', $key => BOUNDARY_MARK]]])))
        ->toBe('unreplayable_stored_content')
        ->and(boundaryRefusal(fn (): array => boundaryMap(['provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [], $key => BOUNDARY_MARK]]])))
        ->toBe('unreplayable_stored_content');
})->with(['Cache_Control', 'CACHE_CONTROL', 'cache_Control']);

it('strips a case variant of cache_control from tool output, at any depth, and counts it', function (): void {
    $removed = 0;
    $out = ToolOutputMarks::strip(['CACHE_CONTROL' => BOUNDARY_MARK, 'a' => ['Cache_Control' => BOUNDARY_MARK, 'cache_control' => BOUNDARY_MARK, 'keep' => 1]], $removed);

    expect($removed)->toBe(3)
        ->and(json_encode($out))->toBe('{"a":{"keep":1}}');
});

it('counts only the exact cache_control key toward the breakpoint budget', function (): void {
    $payload = ['messages' => [['role' => 'user', 'content' => array_fill(0, 6, ['type' => 'text', 'text' => 'x', 'Cache_Control' => BOUNDARY_MARK])]]];

    expect(CacheBreakpointBudget::marks(CacheBreakpointBudget::enforce($payload)))->toHaveCount(0);
});

it('reads tool output once per request, and reports and sends that one reading', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);

    $counter = new class implements JsonSerializable
    {
        public int $calls = 0;

        public function jsonSerialize(): mixed
        {
            $this->calls++;

            return $this->calls === 1 ? ['cache_control' => BOUNDARY_MARK] : ['v' => 1];
        }
    };

    $reports = [];
    $pending = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('toolu_1', 's', [])]),
        new ToolResultMessage([new ToolResult('toolu_1', 's', [], ['o' => $counter])]),
    ])->onCacheMarksDropped(function (array $dropped) use (&$reports): void {
        $reports[] = count($dropped);
    });
    $pending->asText();

    $body = json_decode((string) Http::recorded()->first()[0]->body());

    expect($counter->calls)->toBe(1)
        ->and($reports)->toBe([1])
        ->and(json_encode($body->messages[2]->content[0]->content))->toBe('{"o":{}}');
});

it('reads tool output once even when the aggregate is asked for before and after the send', function (): void {
    Http::fake(['*' => Http::response([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);

    $counter = new class implements JsonSerializable
    {
        public int $calls = 0;

        public function jsonSerialize(): mixed
        {
            $this->calls++;

            return $this->calls === 1 ? ['cache_control' => BOUNDARY_MARK] : ['v' => 1];
        }
    };

    $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('toolu_1', 's', [])]),
        new ToolResultMessage([new ToolResult('toolu_1', 's', [], ['o' => $counter])]),
    ])->toRequest();

    $before = count($request->droppedCacheMarks());
    $request->whileSending(fn () => app(PrismManager::class)->resolve('anthropic')->text($request));
    $after = count($request->droppedCacheMarks());

    expect($counter->calls)->toBe(1)
        ->and([$before, $after])->toBe([1, 1])
        ->and((string) Http::recorded()->first()[0]->body())->not->toContain('"v"');
});

it('refuses tool output JSON cannot encode on Replicate instead of sending an empty result', function (): void {
    $message = new ToolResultMessage([new ToolResult('t1', 's', [], ['bad' => "\xB1\x31"])]);

    expect(boundaryRefusal(fn (): string => ReplicateMap::map([$message])))->toBe('invalid_tool_output');
});

it('refuses tool output JSON cannot encode on OpenAI Responses with a coded error', function (): void {
    $message = new ToolResultMessage([new ToolResult('t1', 's', [], ['bad' => "\xB1\x31"], 'call_1')]);

    expect(boundaryRefusal(fn (): array => (new OpenAIMap([$message], []))()))->toBe('invalid_tool_output');
});

it('keeps a request that has read its tool output serialisable, and reads it again after', function (): void {
    $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('toolu_1', 's', [])]),
        new ToolResultMessage([new ToolResult('toolu_1', 's', [], ['o' => ['cache_control' => BOUNDARY_MARK]])]),
    ])->toRequest();

    expect($request->droppedCacheMarks())->toHaveCount(1);

    $copy = unserialize(serialize($request));

    expect($copy->droppedCacheMarks())->toHaveCount(1)
        ->and(json_encode($copy->messages()[2]->toolResults[0]->result))->toBe('{"o":{}}');
});

it('records nothing in the request when its payload is only projected', function (): void {
    $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('toolu_1', 's', [])]),
        new ToolResultMessage([new ToolResult('toolu_1', 's', [], ['o' => ['cache_control' => BOUNDARY_MARK]])]),
    ])->toRequest();
    $before = serialize($request);

    app(PrismManager::class)->resolve('anthropic')->projectPayload($request, 'text');

    expect(serialize($request))->toBe($before);
});

it('sends a tool call block\'s input as it ran, and treats the rest of a block with a tool_use_id as tool output', function (string $type): void {
    $call = ['type' => $type, 'id' => 'toolu_9', 'tool_use_id' => 'toolu_8', 'name' => 's', 'input' => ['q' => 'a', 'cache_control' => BOUNDARY_MARK], 'cache_control' => BOUNDARY_MARK];

    // A stored client call is sent only where its call and a result answer it.
    [$mapped, , $dropped] = $type === 'tool_use'
        ? boundaryMap(['content_blocks' => [$call]], [new ToolCall('toolu_9', 's', $call['input'])], [new ToolResult('toolu_9', 's', [], 'ok')])
        : boundaryMap(['content_blocks' => [$call]]);
    $expected = $call;
    unset($expected['cache_control']);

    expect($mapped[1]['content'][0])->toBe($expected)
        ->and(array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $dropped))->toBe([
            ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => $type, 'id' => 'toolu_8', 'step' => 0],
        ]);
})->with(['tool_use', 'server_tool_use', 'mcp_tool_use', 'odd_use']);

it('strips and reports every mark in a block with a tool_use_id, whatever its type', function (string $type): void {
    $block = ['type' => $type, 'tool_use_id' => 'x', 'content' => [['type' => 'text', 'text' => 't', 'cache_control' => BOUNDARY_MARK], ['Cache_Control' => BOUNDARY_MARK]]];

    [$mapped, , $dropped] = boundaryMap(['content_blocks' => [$block]]);

    expect(json_encode($mapped[1]['content'][0]))->toBe('{"type":"'.$type.'","tool_use_id":"x","content":[{"type":"text","text":"t"},{}]}')
        ->and($dropped)->toHaveCount(2);
})->with(['other_use', 'web_search_tool_result_use']);

it('strips and reports marks in every key of a tool call block but its input', function (): void {
    $block = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['a' => ['cache_control' => BOUNDARY_MARK]], 'content' => [['cache_control' => BOUNDARY_MARK, 'k' => 1]]];

    [$mapped, , $dropped] = boundaryMap(['content_blocks' => [$block]]);

    expect($mapped[1]['content'][0])->toBe(['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['a' => ['cache_control' => BOUNDARY_MARK]], 'content' => [['k' => 1]]])
        ->and(array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $dropped))->toBe([
            ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'step' => 0],
        ]);
});

it('removes a tool call block\'s own mark without reporting it, when it answers nothing', function (): void {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 's', 'input' => ['cache_control' => BOUNDARY_MARK], 'cache_control' => BOUNDARY_MARK];

    [$mapped, , $dropped] = boundaryMap(['content_blocks' => [$call]], [new ToolCall('toolu_1', 's', $call['input'])], [new ToolResult('toolu_1', 's', [], 'ok')]);

    expect($mapped[1]['content'][0])->toBe(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 's', 'input' => ['cache_control' => BOUNDARY_MARK]])
        ->and($dropped)->toBe([]);
});

it('reads tool output again on a second call, and sends and reports what it holds then', function (): void {
    Http::fakeSequence()
        ->push(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])
        ->push(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);

    // A ToolResult is readonly; what it holds can still change between calls.
    $box = new \stdClass;
    $box->v = 1;
    $toolResult = new ToolResult('toolu_1', 's', [], ['o' => $box]);
    $reports = [];
    $pending = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('toolu_1', 's', [])]),
        new ToolResultMessage([$toolResult]),
    ])->onCacheMarksDropped(function (array $dropped) use (&$reports): void {
        $reports[] = array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $dropped);
    });

    $pending->asText();
    $box->v = 2;
    $box->CACHE_CONTROL = BOUNDARY_MARK;
    $pending->asText();

    $bodies = Http::recorded()->values()->map(fn (array $call): string => json_encode(json_decode((string) $call[0]->body())->messages[2]->content[0]->content));

    expect($bodies->all())->toBe(['{"o":{"v":1}}', '{"o":{"v":2}}'])
        ->and($reports)->toBe([[['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'tool_result', 'id' => 'toolu_1', 'step' => 0]]]);
});
