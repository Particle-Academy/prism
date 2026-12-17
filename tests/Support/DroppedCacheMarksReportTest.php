<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| What a send dropped, reported in full on every send
|--------------------------------------------------------------------------
|
| "Once" is the LOG LINE's rule. A request's droppedCacheMarks(), and the
| onCacheMarksDropped() hook of each send, are complete for that send however
| often the same tool result was read or sent before. The same shape as
| prism-ts and prism-py: one entry per mark.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.mistral.api_key', 'k');
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::preventStrayRequests();
});

/** Tool output holding five marks, at several depths. */
function fiveMarks(): array
{
    return [
        'cache_control' => ['type' => 'ephemeral'],
        'rows' => [
            ['text' => 'a', 'cache_control' => ['type' => 'ephemeral']],
            ['text' => 'b', 'meta' => ['cache_control' => ['type' => 'ephemeral'], 'deeper' => ['cache_control' => null]]],
            (object) ['cache_control' => ['type' => 'ephemeral']],
        ],
    ];
}

function answeredWith(mixed $output): array
{
    return [
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', [])]),
        new ToolResultMessage([new ToolResult('call_1', 'search', [], $output)]),
    ];
}

function toolOutputDrops(int $count, string $type = 'tool_result', string $id = 'call_1', int $step = 0): array
{
    return array_fill(0, $count, ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => $type, 'id' => $id, 'step' => $step]);
}

/** @param  list<list<DroppedCacheMark>>  $reports */
function reportsAsArrays(array $reports): array
{
    return array_map(fn (array $dropped): array => array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $dropped), $reports);
}

function fakeMistralOk(): void
{
    Http::fake(['*' => Http::response([
        'id' => 'x', 'object' => 'chat.completion', 'model' => 'mistral-large-latest', 'created' => 1,
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
    ])]);
}

function fakeAnthropicOk(): void
{
    Http::fake(['*' => Http::response([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);
}

it('lists every mark a request\'s tool output drops, complete on every read, logging nothing', function (): void {
    Log::spy();
    $request = Prism::text()->using('mistral', 'mistral-large-latest')->withMessages(answeredWith(fiveMarks()))->toRequest();

    $first = array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $request->droppedCacheMarks());
    $request->messages();
    $second = array_map(fn (DroppedCacheMark $mark): array => $mark->toArray(), $request->droppedCacheMarks());

    expect($first)->toBe(toolOutputDrops(5))
        ->and($second)->toBe(toolOutputDrops(5));
    Log::shouldHaveReceived('warning')->once();
});

it('reports to the hook in full on every send, with one log line overall', function (): void {
    Log::spy();
    fakeMistralOk();
    $messages = answeredWith(fiveMarks());
    $reports = [];
    $hook = function (array $dropped) use (&$reports): void {
        $reports[] = $dropped;
    };

    Prism::text()->using('mistral', 'mistral-large-latest')->withMessages($messages)->onCacheMarksDropped($hook)->asText();
    Prism::text()->using('mistral', 'mistral-large-latest')->withMessages($messages)->onCacheMarksDropped($hook)->asText();

    expect(reportsAsArrays($reports))->toBe([toolOutputDrops(5), toolOutputDrops(5)])
        ->and(Http::recorded())->toHaveCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line): bool => str_contains($line, 'dropped 5 tool_output cache breakpoint(s) from "tool_result" "call_1"'));
});

it('reports to the hook in full when the messages were read before the send, and before anything is sent', function (string $how): void {
    fakeMistralOk();
    $reports = [];
    $sentBeforeReport = null;
    $pending = Prism::text()->using('mistral', 'mistral-large-latest')->withMessages(answeredWith(fiveMarks()))
        ->onCacheMarksDropped(function (array $dropped) use (&$reports, &$sentBeforeReport): void {
            $sentBeforeReport ??= count(Http::recorded());
            $reports[] = $dropped;
        });
    $pending->toRequest()->messages();

    if ($how === 'stream') {
        foreach ($pending->asStream() as $event) {
            // drain
        }
    } else {
        $pending->asText();
    }

    expect(reportsAsArrays($reports))->toBe([toolOutputDrops(5)])
        ->and($sentBeforeReport)->toBe(0);
})->with(['text', 'stream']);

it('reports to the hook of a structured send', function (): void {
    fakeMistralOk();
    $reports = [];

    try {
        Prism::structured()->using('mistral', 'mistral-large-latest')
            ->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))
            ->withMessages(answeredWith(fiveMarks()))
            ->onCacheMarksDropped(function (array $dropped) use (&$reports): void {
                $reports[] = $dropped;
            })
            ->asStructured();
    } catch (\Throwable) {
        // The fake's reply is not the schema; only the report matters here.
    }

    expect(reportsAsArrays($reports))->toBe([toolOutputDrops(5)]);
});

it('does not call the hook when nothing was dropped', function (): void {
    fakeMistralOk();
    $calls = 0;

    Prism::text()->using('mistral', 'mistral-large-latest')->withMessages(answeredWith(['rows' => ['plain']]))
        ->onCacheMarksDropped(function () use (&$calls): void {
            $calls++;
        })->asText();

    expect($calls)->toBe(0);
});

it('reports a replayed Anthropic server tool result\'s marks and the breakpoints the budget dropped, with their places', function (): void {
    fakeAnthropicOk();
    $reports = [];
    $stable = fn (string $text): UserMessage => (new UserMessage($text))->withCacheHint(CacheStability::Stable);

    Prism::text()->using('anthropic', 'claude-sonnet-5-5')
        ->withMessages([
            (new UserMessage('one'))->withProviderOptions(['cacheType' => 'ephemeral']),
            new AssistantMessage('a', additionalContent: ['content_blocks' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'cache_control' => ['type' => 'ephemeral']], ['cache_control' => ['type' => 'ephemeral']]]],
                ['type' => 'text', 'text' => 'done'],
            ]]),
            (new UserMessage('two'))->withProviderOptions(['cacheType' => 'ephemeral']),
            new AssistantMessage('b'),
            (new UserMessage('three'))->withProviderOptions(['cacheType' => 'ephemeral']),
            new AssistantMessage('c'),
            (new UserMessage('four'))->withProviderOptions(['cacheType' => 'ephemeral']),
            new AssistantMessage('d'),
            $stable('five'),
            new UserMessage('six'),
        ])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->onCacheMarksDropped(function (array $dropped) use (&$reports): void {
            $reports[] = $dropped;
        })
        ->asText();

    $all = array_merge(...reportsAsArrays($reports));

    expect(array_values(array_filter($all, fn (array $mark): bool => $mark['origin'] === 'tool_output')))
        ->toBe(toolOutputDrops(2, 'web_search_tool_result', 'srvtoolu_1'));
    expect(array_values(array_filter($all, fn (array $mark): bool => $mark['origin'] !== 'tool_output')))
        ->toBe([
            ['origin' => 'automatic', 'location' => 'cache_control', 'reason' => 'breakpoint_limit', 'step' => 0],
            ['origin' => 'derived', 'location' => 'messages.8.content.0', 'reason' => 'breakpoint_limit', 'step' => 0],
        ]);
    expect(Http::recorded())->toHaveCount(1);
});

it('calls no hook when a payload is only projected, never sent', function (): void {
    $calls = 0;
    $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')
        ->withMessages(answeredWith(fiveMarks()))
        ->onCacheMarksDropped(function () use (&$calls): void {
            $calls++;
        })->toRequest();

    app(PrismManager::class)->resolve('anthropic')->projectPayload($request, 'text');

    expect($calls)->toBe(0)
        ->and(Http::recorded())->toHaveCount(0);
});

it('writes each entry in the shape prism-ts and prism-py use', function (): void {
    expect(DroppedCacheMark::toolOutput('tool_result', 'call_1')->toArray())
        ->toBe(['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'tool_result', 'id' => 'call_1', 'step' => 0])
        ->and(DroppedCacheMark::breakpoint('derived', 'messages.3.content.0', 'ttl_order')->atStep(2)->toArray())
        ->toBe(['origin' => 'derived', 'location' => 'messages.3.content.0', 'reason' => 'ttl_order', 'step' => 2]);
});
