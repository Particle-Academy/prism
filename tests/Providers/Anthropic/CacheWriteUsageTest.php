<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\ValueObjects\Usage;

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
});

/**
 * @return array<int, ?int>
 */
function cacheWrites(Usage $usage): array
{
    return [$usage->cacheWriteInputTokens, $usage->cacheWrite5mInputTokens, $usage->cacheWrite1hInputTokens];
}

/**
 * @param  array<string, mixed>  $start
 * @param  array<string, mixed>  $delta
 */
function fakeCacheWriteStream(array $start, array $delta): void
{
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => 'claude-opus-5-5', 'usage' => $start]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hi']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => $delta],
        ['type' => 'message_stop'],
    ];

    Http::fake(['*' => Http::response(
        implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)),
        200,
        ['Content-Type' => 'text/event-stream'],
    )])->preventStrayRequests();
}

it('reports the cache writes of each lifetime', function (string $mode, array $reported, array $expected): void {
    Http::fake(['*' => Http::response([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => '{"answer":"Hi"}']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5, ...$reported],
    ])])->preventStrayRequests();

    $response = $mode === 'text'
        ? Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('Hi')->asText()
        : Prism::structured()->using('anthropic', 'claude-opus-5-5')->withPrompt('Hi')
            ->withSchema(new ObjectSchema('output', 'The output', [new StringSchema('answer', 'The answer')], ['answer']))
            ->asStructured();

    expect(cacheWrites($response->steps[0]->usage))->toBe($expected)
        ->and(cacheWrites($response->usage))->toBe($expected);
})->with(['text', 'structured'])->with([
    'both lifetimes' => [
        ['cache_creation_input_tokens' => 248, 'cache_creation' => ['ephemeral_5m_input_tokens' => 148, 'ephemeral_1h_input_tokens' => 100]],
        [248, 148, 100],
    ],
    'no writes' => [
        ['cache_creation_input_tokens' => 0, 'cache_creation' => ['ephemeral_5m_input_tokens' => 0, 'ephemeral_1h_input_tokens' => 0]],
        [0, 0, 0],
    ],
    'not reported' => [['cache_creation_input_tokens' => 248], [248, null, null]],
]);

it('reports the cache writes of each lifetime in a stream', function (array $delta, array $expected): void {
    fakeCacheWriteStream([
        'input_tokens' => 10,
        'output_tokens' => 1,
        'cache_creation_input_tokens' => 248,
        'cache_creation' => ['ephemeral_5m_input_tokens' => 148, 'ephemeral_1h_input_tokens' => 100],
    ], ['output_tokens' => 5, ...$delta]);

    $events = collect(iterator_to_array(
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('Hi')->asStream(), false
    ));

    foreach ([StepFinishEvent::class, StreamEndEvent::class] as $class) {
        $event = $events->whereInstanceOf($class)->sole();

        expect(cacheWrites($event->usage))->toBe($expected)
            ->and($event->toArray()['usage'])->toBe($event->usage->toArray());
    }
})->with([
    'only at the start' => [[], [248, 148, 100]],
    'the same total again' => [['cache_creation_input_tokens' => 248], [248, 148, 100]],
    'new numbers' => [
        ['cache_creation_input_tokens' => 50, 'cache_creation' => ['ephemeral_5m_input_tokens' => 50, 'ephemeral_1h_input_tokens' => 0]],
        [50, 50, 0],
    ],
    'a new total without lifetimes' => [['cache_creation_input_tokens' => 50], [50, null, null]],
]);
