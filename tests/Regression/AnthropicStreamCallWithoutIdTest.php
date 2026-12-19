<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A streamed Anthropic tool_use that arrives without an id is given one id
 * when it is received. The tool runs once, and the next request carries the
 * call and its result under that one id, so Prism's own turn is sent.
 */

/** @param  array<string, mixed>  $start */
function anthropicNoIdStream(array $start): string
{
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'm1', 'model' => 'm', 'role' => 'assistant', 'content' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', ...$start, 'name' => 'probe', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

function anthropicNoIdDone(): string
{
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'm2', 'model' => 'm', 'role' => 'assistant', 'content' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
        ['type' => 'message_stop'],
    ];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

it('sends its own next turn for a streamed call received without an id, under one id', function (array $start): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    $headers = ['Content-Type' => 'text/event-stream'];
    Http::fake(['*' => Http::sequence()->push(anthropicNoIdStream($start), 200, $headers)->push(anthropicNoIdDone(), 200, $headers)])
        ->preventStrayRequests();

    $runs = 0;
    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q', false)->using(function (string $q = '') use (&$runs): string {
        $runs++;

        return 'ran';
    });

    $error = null;

    try {
        iterator_to_array(Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asStream(), false);
    } catch (\Throwable $e) {
        $error = $e::class;
    }

    $bodies = Http::recorded()->map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true))->values();

    expect($error)->toBeNull()
        ->and($runs)->toBe(1)
        ->and($bodies)->toHaveCount(2);

    $assistant = $bodies[1]['messages'][1]['content'];
    $result = $bodies[1]['messages'][2]['content'];
    $useIds = array_column(array_filter($assistant, fn (array $block): bool => $block['type'] === 'tool_use'), 'id');
    $resultIds = array_column(array_filter($result, fn (array $block): bool => $block['type'] === 'tool_result'), 'tool_use_id');

    expect($useIds)->toHaveCount(1)
        ->and($resultIds)->toBe($useIds)
        ->and($useIds[0])->toMatch('/\A[a-zA-Z0-9_-]+\z/');
})->with(['no id' => [[]], 'an empty id' => [['id' => '']], 'a number' => [['id' => 7]], 'null' => [['id' => null]]]);

it('sends a later turn rebuilt from the stream of a call received without an id', function (array $start): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    $headers = ['Content-Type' => 'text/event-stream'];
    Http::fake(['*' => Http::sequence()->push(anthropicNoIdStream($start), 200, $headers)->push(anthropicNoIdDone(), 200, $headers)->push(anthropicNoIdDone(), 200, $headers)])
        ->preventStrayRequests();

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q', false)->using(fn (string $q = ''): string => 'ran');
    $events = iterator_to_array(Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asStream(), false);

    $error = null;

    try {
        iterator_to_array(Prism::text()->using('anthropic', 'claude-opus-5-5')->withTools([$tool])->withMessages([
            new UserMessage('go'),
            ...StreamedMessages::fromEvents($events)->all(),
            new UserMessage('again'),
        ])->asStream(), false);
    } catch (\Throwable $e) {
        $error = $e::class.': '.$e->getMessage();
    }

    expect($error)->toBeNull()
        ->and(Http::recorded())->toHaveCount(3);

    $third = json_decode((string) Http::recorded()->values()[2][0]->body(), true);
    $useIds = array_column(array_filter($third['messages'][1]['content'], fn (array $block): bool => $block['type'] === 'tool_use'), 'id');
    $resultIds = array_column(array_filter($third['messages'][2]['content'], fn (array $block): bool => $block['type'] === 'tool_result'), 'tool_use_id');

    expect($useIds)->toHaveCount(1)->and($resultIds)->toBe($useIds);
})->with(['no id' => [[]], 'an empty id' => [['id' => '']], 'a number' => [['id' => 7]]]);
