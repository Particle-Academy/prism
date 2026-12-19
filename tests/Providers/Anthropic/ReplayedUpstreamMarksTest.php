<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
|--------------------------------------------------------------------------
| Upstream content never carries the caller's caching intent
|--------------------------------------------------------------------------
|
| A reply replayed into the next step (in one run, or from a stored turn)
| may hold a block-level cache_control that the caller never placed. It is
| removed from the replayed block, and only the key itself: a thinking
| block's signature, and every other field, go back byte for byte. A tool
| call's input is data and is never touched. The caller's own cacheType is
| applied after, and kept.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    Http::preventStrayRequests();
});

const G532_MARK = ['type' => 'ephemeral', 'ttl' => '1h'];

/** @return array<int, array<string, mixed>> */
function upstreamMarksStepOneContent(): array
{
    return [
        ['type' => 'thinking', 'thinking' => 'Look it up.', 'signature' => 'sig-AbC123==', 'cache_control' => G532_MARK],
        ['type' => 'redacted_thinking', 'data' => 'opaque==', 'cache_control' => G532_MARK],
        ['type' => 'text', 'text' => 'Checking.', 'cache_control' => G532_MARK, 'citations' => null],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'search', 'input' => ['q' => 'x', 'cache_control' => ['type' => 'ephemeral']], 'cache_control' => G532_MARK],
    ];
}

/** @param  array<int, array<string, mixed>>  $content */
function upstreamMarksReply(array $content, string $stop): array
{
    return [
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ];
}

/** The step-2 request body, decoded, and as sent. */
function upstreamMarksStepTwo(): array
{
    $calls = Http::recorded()->values();
    expect($calls)->toHaveCount(2);
    $raw = (string) $calls[1][0]->body();

    return [json_decode($raw, true), $raw];
}

/** @param  array<string, mixed>  $block */
function upstreamMarksWithoutMark(array $block): array
{
    unset($block['cache_control']);

    return $block;
}

it('sends no upstream mark in the next step of one run, and keeps the caller\'s own cacheType', function (): void {
    Http::fakeSequence()
        ->push(upstreamMarksReply(upstreamMarksStepOneContent(), 'tool_use'))
        ->push(upstreamMarksReply([['type' => 'text', 'text' => 'Done.']], 'end_turn'));

    Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withTools([Tool::as('search')->for('Search')->withStringParameter('q', 'Query')->using(fn (string $q): string => 'found')])
        ->withMaxSteps(2)
        ->withMessages([(new UserMessage('Find x'))->withProviderOptions(['cacheType' => 'ephemeral'])])
        ->asText();

    [$body, $raw] = upstreamMarksStepTwo();
    $replayed = $body['messages'][1]['content'];

    // Every replayed block is the original minus exactly its cache_control,
    // compared on the JSON as sent: same keys, same order, same values.
    $expected = array_map(upstreamMarksWithoutMark(...), upstreamMarksStepOneContent());
    expect(json_encode($replayed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->toBe(json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    // The one mark inside the tool input is data, sent as it ran; the caller's
    // own mark is on its user message. Nothing else.
    expect(substr_count((string) $raw, '"cache_control"'))->toBe(2);
    expect($replayed[3]['input'])->toBe(['q' => 'x', 'cache_control' => ['type' => 'ephemeral']]);
    expect($body['messages'][0]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral']);
});

it('removes an upstream mark from stored content and thinking blocks, and leaves an unmarked thinking block byte-identical', function (string $stored): void {
    Http::fake(['*' => Http::response(upstreamMarksReply([['type' => 'text', 'text' => 'ok']], 'end_turn'))]);
    $plainThinking = ['type' => 'thinking', 'thinking' => 'No mark here.', 'signature' => 'sig-ZZ+/=='];
    $blocks = [$plainThinking, ...array_slice(upstreamMarksStepOneContent(), 0, 2)];

    Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withMessages([
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: [$stored => $blocks]),
            new UserMessage('next'),
        ])
        ->asText();

    $raw = (string) Http::recorded()->values()[0][0]->body();
    $sent = json_decode($raw, true)['messages'][1]['content'];

    expect(json_encode($sent[0]))->toBe(json_encode($plainThinking))
        ->and(json_encode($sent[1]))->toBe(json_encode(upstreamMarksWithoutMark($blocks[1])))
        ->and(json_encode($sent[2]))->toBe(json_encode(upstreamMarksWithoutMark($blocks[2])))
        ->and(substr_count($raw, '"cache_control"'))->toBe(0);
})->with(['content_blocks', 'thinking_blocks']);

it('places the caller\'s cacheType on a replayed turn after the upstream mark is gone', function (): void {
    Http::fake(['*' => Http::response(upstreamMarksReply([['type' => 'text', 'text' => 'ok']], 'end_turn'))]);

    Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withMessages([
            new UserMessage('q'),
            (new AssistantMessage('a', additionalContent: ['content_blocks' => [
                ['type' => 'text', 'text' => 'first', 'cache_control' => G532_MARK],
                ['type' => 'text', 'text' => 'last'],
            ]]))->withProviderOptions(['cacheType' => 'ephemeral']),
            new UserMessage('next'),
        ])
        ->asText();

    $sent = json_decode((string) Http::recorded()->values()[0][0]->body(), true)['messages'][1]['content'];

    expect($sent[0])->toBe(['type' => 'text', 'text' => 'first'])
        ->and($sent[1])->toBe(['type' => 'text', 'text' => 'last', 'cache_control' => ['type' => 'ephemeral']]);
});

it('replays a stored tool call whose input holds a cache_control key byte-identical', function (string $type): void {
    Http::fake(['*' => Http::response(upstreamMarksReply([['type' => 'text', 'text' => 'ok']], 'end_turn'))]);
    $call = ['type' => $type, 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x', 'cache_control' => ['type' => 'ephemeral'], 'nested' => ['cache_control' => null]]];
    $blocks = [$call, ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []], ['type' => 'text', 'text' => 'done']];

    Prism::text()
        ->using('anthropic', 'claude-sonnet-5-5')
        ->withMessages([
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: ['content_blocks' => $blocks]),
            new UserMessage('next'),
        ])
        ->asText();

    $sent = json_decode((string) Http::recorded()->values()[0][0]->body(), true)['messages'][1]['content'];

    expect(json_encode($sent[0]))->toBe(json_encode($call));
})->with(['server_tool_use', 'mcp_tool_use']);
