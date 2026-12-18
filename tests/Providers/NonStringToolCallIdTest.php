<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Tool;

/*
|--------------------------------------------------------------------------
| A tool call received with an id that is not text is given a fresh one
|--------------------------------------------------------------------------
|
| A call id on the model wire that is not a string (a number, a boolean, a
| list) is no id anything could pair by. It is treated as missing: the call
| gets one fresh id for its provider when it is received, and that same id
| names the call in the run, the events, what is stored and what is sent
| back. The received value is never turned into text.
|
*/

/** @return array<string, string> provider => the shape a fresh id takes */
function nonStringIdFormats(): array
{
    return [
        'anthropic' => '/\Aanthropic_[0-9A-Z]{26}\z/',
        'openai-chat' => '/\Aopenai_[0-9A-Z]{26}\z/',
        'mistral' => '/\A[a-zA-Z0-9]{9}\z/',
        'groq' => '/\Agroq_[0-9A-Z]{26}\z/',
    ];
}

/** @param  list<array<string, mixed>>  $events */
function nonStringIdSse(array $events, bool $done): string
{
    return implode('', array_map(
        fn (array $event): string => (isset($event['type']) && ! str_contains((string) $event['type'], '.') ? 'event: '.$event['type']."\n" : '').'data: '.json_encode($event)."\n\n",
        $events,
    )).($done ? "data: [DONE]\n\n" : '');
}

/**
 * The provider's reply holding one call to `probe` under $id, then a text
 * reply, each whole or as a stream.
 *
 * @return array{0: mixed, 1: mixed}
 */
function nonStringIdReplies(string $provider, mixed $id, bool $stream): array
{
    if ($provider === 'anthropic') {
        $usage = ['input_tokens' => 1, 'output_tokens' => 1];
        $call = ['type' => 'tool_use', 'id' => $id, 'name' => 'probe', 'input' => ['q' => 'a']];

        if (! $stream) {
            return [
                ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [$call], 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => $usage],
                ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => $usage],
            ];
        }

        return [nonStringIdSse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [...$call, 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ], false), nonStringIdSse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ], false)];
    }

    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    $call = ['id' => $id, 'type' => 'function', 'function' => ['name' => 'probe', 'arguments' => '{"q":"a"}']];

    if (! $stream) {
        return [
            ['id' => 'c1', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [$call]], 'finish_reason' => 'tool_calls']], 'usage' => $usage],
            ['id' => 'c2', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => $usage],
        ];
    }

    $chunk = fn (array $delta, ?string $finish, string $cid): array => ['id' => $cid, 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];

    return [nonStringIdSse([
        $chunk(['role' => 'assistant', 'content' => ''], null, 'c1'),
        $chunk(['tool_calls' => [['index' => 0, ...$call]]], null, 'c1'),
        [...$chunk([], 'tool_calls', 'c1'), 'usage' => $usage],
    ], true), nonStringIdSse([
        $chunk(['role' => 'assistant', 'content' => 'done'], null, 'c2'),
        [...$chunk([], 'stop', 'c2'), 'usage' => $usage],
    ], true)];
}

/**
 * Every call id and result id the second request sends.
 *
 * @return array{0: list<mixed>, 1: list<mixed>}
 */
function nonStringIdSentBack(): array
{
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(2);

    /** @var HttpRequest $request */
    $request = $recorded[1][0];
    $calls = [];
    $results = [];

    foreach ($request->data()['messages'] as $message) {
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            match ($block['type'] ?? null) {
                'tool_use' => $calls[] = $block['id'],
                'tool_result' => $results[] = $block['tool_use_id'],
                default => null,
            };
        }

        array_push($calls, ...array_column($message['tool_calls'] ?? [], 'id'));

        if (($message['role'] ?? null) === 'tool') {
            $results[] = $message['tool_call_id'];
        }
    }

    return [$calls, $results];
}

it('gives a call received with an id that is not text one fresh id, used by the run, its events and the replay', function (string $provider, string $delivery, mixed $id): void {
    $stream = $delivery === 'streamed';
    config()->set('prism.providers.openai.api_format', 'chat_completions');

    foreach (['openai', 'anthropic', 'mistral', 'groq'] as $configured) {
        config()->set("prism.providers.$configured.api_key", 'fake');
    }

    Http::preventStrayRequests();
    [$first, $second] = nonStringIdReplies($provider, $id, $stream);
    $headers = $stream ? ['Content-Type' => 'text/event-stream'] : [];
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)]);

    $ran = [];
    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return 'ran '.$q;
    });
    $pending = Prism::text()
        ->using($provider === 'openai-chat' ? 'openai' : $provider, 'm')
        ->withPrompt('p')->withTools([$tool])->withMaxSteps(3);

    $seen = [];

    if ($stream) {
        foreach ($pending->asStream() as $event) {
            if ($event instanceof ToolCallEvent) {
                $seen[] = $event->toolCall->id;
            }
            if ($event instanceof ToolResultEvent) {
                $seen[] = $event->toolResult->toolCallId;
            }
        }
    } else {
        $response = $pending->asText();
        $seen = [$response->steps[0]->toolCalls[0]->id, $response->steps[0]->toolResults[0]->toolCallId];
        expect($response->text)->toBe('done');
    }

    expect($ran)->toBe(['a'])
        ->and($seen)->toHaveCount(2)
        ->and($seen[0])->toBeString()->toMatch(nonStringIdFormats()[$provider])
        ->and($seen[1])->toBe($seen[0]);

    [$calls, $results] = nonStringIdSentBack();

    expect($calls)->toBe([$seen[0]])
        ->and($results)->toBe([$seen[0]]);
})->with(array_keys(nonStringIdFormats()))->with(['complete', 'streamed'])->with([
    'int' => [1],
    'zero' => [0],
    'float' => [1.5],
    'bool' => [true],
    'list' => [['x']],
]);
