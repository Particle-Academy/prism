<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| One call, every request of its tool loop, every drop exactly once
|--------------------------------------------------------------------------
|
| Three requests: each of the first two replies holds a server tool result
| whose content carries cache marks, and a client tool call. The next request
| replays it: its marks are reported in the first request that carries it,
| and not again when a later request replays it. The request's automatic
| breakpoint is dropped from every request, and reported for each.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::preventStrayRequests();
});

/** @return array<int, array<string, mixed>> */
function stepsReplyContent(int $step, int $marks): array
{
    $results = [];
    for ($i = 0; $i < $marks; $i++) {
        $results[] = ['type' => 'web_search_result', 'url' => "https://example.com/{$step}/{$i}", 'title' => 't', 'encrypted_content' => 'e', 'cache_control' => ['type' => 'ephemeral']];
    }

    return [
        ['type' => 'server_tool_use', 'id' => "srvtoolu_{$step}", 'name' => 'web_search', 'input' => ['query' => 'q']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => "srvtoolu_{$step}", 'content' => $results],
        ['type' => 'tool_use', 'id' => "toolu_{$step}", 'name' => 'search', 'input' => ['q' => 'x']],
    ];
}

function stepsFinalText(bool $structured): string
{
    return $structured ? '{"answer":"done"}' : 'done';
}

/** @return list<array<string, mixed>> */
function stepsReplies(bool $structured): array
{
    $reply = fn (array $content, string $stop): array => [
        'id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ];

    return [
        $reply(stepsReplyContent(1, 2), 'tool_use'),
        $reply(stepsReplyContent(2, 3), 'tool_use'),
        $reply([['type' => 'text', 'text' => stepsFinalText($structured)]], 'end_turn'),
    ];
}

/** The reply as Anthropic streams it. */
function stepsSse(array $reply): string
{
    $events = [['message_start', ['type' => 'message_start', 'message' => [...$reply, 'content' => [], 'stop_reason' => null]]]];

    foreach ($reply['content'] as $index => $block) {
        if ($block['type'] === 'text') {
            $events[] = ['content_block_start', ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'text', 'text' => '']]];
            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]]];
        } elseif (in_array($block['type'], ['tool_use', 'server_tool_use'], true)) {
            $events[] = ['content_block_start', ['type' => 'content_block_start', 'index' => $index, 'content_block' => [...$block, 'input' => new \stdClass]]];
            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]]];
        } else {
            $events[] = ['content_block_start', ['type' => 'content_block_start', 'index' => $index, 'content_block' => $block]];
        }
        $events[] = ['content_block_stop', ['type' => 'content_block_stop', 'index' => $index]];
    }

    $events[] = ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => $reply['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]]];
    $events[] = ['message_stop', ['type' => 'message_stop']];

    return implode('', array_map(fn (array $event): string => "event: {$event[0]}\ndata: ".json_encode($event[1])."\n\n", $events));
}

function fakeSteps(string $mode): void
{
    $sequence = Http::fakeSequence();
    foreach (stepsReplies($mode === 'structured') as $reply) {
        $mode === 'stream'
            ? $sequence->push(stepsSse($reply), 200, ['Content-Type' => 'text/event-stream'])
            : $sequence->push($reply);
    }
}

/** Four explicit marks and an automatic one: the automatic one is dropped from every request. */
function stepsPending(string $mode, array &$reports, ?\Closure $hook = null): mixed
{
    $marked = fn (string $text): UserMessage => (new UserMessage($text))->withProviderOptions(['cacheType' => 'ephemeral']);
    $messages = [$marked('a'), new AssistantMessage('1'), $marked('b'), new AssistantMessage('2'), $marked('c'), new AssistantMessage('3'), $marked('d'), new AssistantMessage('4'), new UserMessage('go')];
    $hook ??= function (array $dropped) use (&$reports): void {
        $reports[] = [count(Http::recorded()), array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $dropped)];
    };
    $tool = Tool::as('search')->for('Search')->withStringParameter('q', 'Query')->using(fn (string $q): string => 'found');

    $pending = $mode === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('answer', 'a')], ['answer']))
        : Prism::text();

    return $pending->using('anthropic', 'claude-sonnet-5-5')
        ->withTools([$tool])
        ->withMaxSteps(5)
        ->withMessages($messages)
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->onCacheMarksDropped($hook);
}

function stepsRun(mixed $pending, string $mode): void
{
    match ($mode) {
        'text' => $pending->asText(),
        'structured' => $pending->asStructured(),
        'stream' => (function () use ($pending): void {
            foreach ($pending->asStream() as $event) {
                // drain
            }
        })(),
    };
}

function stepsBreakpoint(int $step): array
{
    return ['origin' => 'automatic', 'location' => 'cache_control', 'reason' => 'breakpoint_limit', 'step' => $step];
}

function stepsToolOutput(int $count, int $step): array
{
    return array_fill(0, $count, ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'web_search_tool_result', 'id' => "srvtoolu_{$step}", 'step' => $step]);
}

it('reports each request\'s drops once, before it is sent, across every step of the tool loop', function (string $mode): void {
    fakeSteps($mode);
    $reports = [];

    stepsRun(stepsPending($mode, $reports), $mode);

    expect(Http::recorded())->toHaveCount(3);
    // [requests already sent when the hook ran, the marks it heard]
    expect($reports)->toBe([
        [0, [stepsBreakpoint(0)]],
        [1, [...stepsToolOutput(2, 1), stepsBreakpoint(1)]],
        [2, [...stepsToolOutput(3, 2), stepsBreakpoint(2)]],
    ]);

    // Nothing from the replies reached the wire.
    foreach (Http::recorded() as [$request]) {
        expect(substr_count((string) $request->body(), '"cache_control"'))->toBe(4);
    }
})->with(['text', 'stream', 'structured']);

it('holds the aggregate of every report of the call, in step order', function (): void {
    fakeSteps('text');
    $reports = [];
    $pending = stepsPending('text', $reports);
    $request = $pending->toRequest();

    $request->whileSending(fn () => app(PrismManager::class)->resolve('anthropic')->text($request));

    $aggregate = array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $request->droppedCacheMarks());

    expect($aggregate)->toBe(array_merge(...array_column($reports, 1)))
        ->and(count($aggregate))->toBe(8)
        ->and($request->droppedCacheMarks())->toEqual($request->droppedCacheMarks());
});

it('sends nothing more once the hook throws, and the caller gets the hook\'s exception unchanged', function (string $mode, int $throwAt): void {
    fakeSteps($mode);
    $reports = [];
    $thrown = new RuntimeException('hook refused');
    $calls = 0;
    $hook = function () use (&$calls, $throwAt, $thrown): void {
        if ($calls++ === $throwAt) {
            throw $thrown;
        }
    };

    $caught = null;
    try {
        stepsRun(stepsPending($mode, $reports, $hook), $mode);
    } catch (\Throwable $e) {
        $caught = $e;
    }

    expect($caught)->toBe($thrown)
        ->and(Http::recorded())->toHaveCount($throwAt);
})->with(['text', 'stream', 'structured'])->with([0, 1]);
