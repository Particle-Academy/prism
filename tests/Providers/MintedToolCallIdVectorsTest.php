<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;

/*
|--------------------------------------------------------------------------
| The pinned minted-id vectors, complete and streamed
|--------------------------------------------------------------------------
|
| Each `core.minted` vector of the shared wire-id corpus is a provider reply
| whose tool calls have no id, or an id of "". Delivered whole and as a
| stream, every call must come out with a fresh id of the pinned shape, no
| two alike, and the reply replayed as history (each call answered) must be
| sent under those ids rather than refused.
|
*/

/** @return array<string, array<string, mixed>> */
function mintedVectors(): array
{
    $corpus = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true);

    return collect($corpus['core']['minted']['vectors'])->keyBy('id')->all();
}

/** @return list<array{0: string, 1: string}> vector id and delivery, one per pinned pair */
function mintedCases(): array
{
    $cases = [];

    foreach (mintedVectors() as $id => $vector) {
        foreach ($vector['delivery'] as $delivery) {
            $cases["{$id} ({$delivery})"] = [$id, $delivery];
        }
    }

    return $cases;
}

/** @param  list<array<string, mixed>>  $events */
function mintedSse(array $events, bool $done = false): string
{
    return implode('', array_map(fn (array $event): string => (isset($event['type']) && str_contains((string) $event['type'], '_') && ! str_contains((string) $event['type'], '.') ? 'event: '.$event['type']."\n" : '').'data: '.json_encode($event)."\n\n", $events)).($done ? "data: [DONE]\n\n" : '');
}

/**
 * The provider's reply holding the vector's tool calls, then a text reply,
 * each whole or as a stream.
 *
 * @param  list<array<string, mixed>>  $calls
 * @return array{0: mixed, 1: mixed}
 */
function mintedReplies(string $provider, array $calls, bool $stream): array
{
    if ($provider === 'anthropic') {
        $usage = ['input_tokens' => 1, 'output_tokens' => 1];

        if (! $stream) {
            return [
                ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $calls, 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => $usage],
                ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => $usage],
            ];
        }

        $events = [['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]]];

        foreach ($calls as $index => $call) {
            $input = $call['input'];
            $call['input'] = (object) [];
            $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $call];
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($input)]];
            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }

        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
        $events[] = ['type' => 'message_stop'];

        return [mintedSse($events), mintedSse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ])];
    }

    if ($provider === 'openai-responses') {
        $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2];
        $message = ['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'done']]];

        if (! $stream) {
            return [
                ['id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => $calls, 'usage' => $usage],
                ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [$message], 'usage' => $usage],
            ];
        }

        $events = [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm']]];

        foreach ($calls as $index => $call) {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$call, 'arguments' => '', 'status' => 'in_progress']];
            $events[] = ['type' => 'response.function_call_arguments.delta', 'output_index' => $index, 'item_id' => $call['id'], 'delta' => $call['arguments']];
            $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $call['id'], 'arguments' => $call['arguments']];
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $call];
        }

        $events[] = ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $calls, 'usage' => $usage]];

        return [mintedSse($events), mintedSse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'm']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$message, 'content' => []]],
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'item_id' => 'msg_1', 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_2', 'model' => 'm', 'status' => 'completed', 'output' => [$message], 'usage' => $usage]],
        ])];
    }

    // OpenAI Chat Completions and Mistral share the chat reply shape.
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

    if (! $stream) {
        return [
            ['id' => 'c1', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $calls], 'finish_reason' => 'tool_calls']], 'usage' => $usage],
            ['id' => 'c2', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => $usage],
        ];
    }

    $chunk = fn (array $delta, ?string $finish, string $id): array => ['id' => $id, 'object' => 'chat.completion.chunk', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];
    $events = [$chunk(['role' => 'assistant', 'content' => ''], null, 'c1')];

    foreach ($calls as $index => $call) {
        $events[] = $chunk(['tool_calls' => [['index' => $index, ...$call]]], null, 'c1');
    }

    $events[] = [...$chunk([], 'tool_calls', 'c1'), 'usage' => $usage];

    return [mintedSse($events, true), mintedSse([
        $chunk(['role' => 'assistant', 'content' => 'done'], null, 'c2'),
        [...$chunk([], 'stop', 'c2'), 'usage' => $usage],
    ], true)];
}

it('mints ids of the pinned shape for calls received without one, and sends the replay', function (string $name, string $delivery): void {
    $vector = mintedVectors()[$name];
    $provider = $vector['provider'];
    $shape = $vector['expected']['shape'];
    $stream = $delivery === 'streamed';

    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');

    foreach (['openai', 'anthropic', 'mistral'] as $configured) {
        config()->set("prism.providers.$configured.api_key", 'fake');
    }

    Http::preventStrayRequests();
    [$first, $second] = mintedReplies($provider, $vector['response']['tool_calls'], $stream);
    $headers = $stream ? ['Content-Type' => 'text/event-stream'] : [];
    Http::fake(['*' => Http::sequence()->push($first, 200, $headers)->push($second, 200, $headers)]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran '.$q);
    $pending = Prism::text()
        ->using(in_array($provider, ['openai-chat', 'openai-responses'], true) ? 'openai' : $provider, 'm')
        ->withPrompt('p')->withTools([$tool])->withMaxSteps(3);

    /** @var list<ToolCall> $calls */
    $calls = [];

    if ($stream) {
        foreach ($pending->asStream() as $event) {
            if ($event instanceof ToolCallEvent) {
                $calls[] = $event->toolCall;
            }
        }
    } else {
        $calls = $pending->asText()->steps[0]->toolCalls;
    }

    expect($calls)->toHaveCount(count($vector['response']['tool_calls']));

    $responses = $provider === 'openai-responses';
    $ids = array_map(fn (ToolCall $call): string => (string) ($responses ? $call->resultId : $call->id), $calls);
    $pattern = '/'.($responses ? $shape['call_id_pattern'] : $shape['id_pattern']).'/D';

    foreach ($ids as $id) {
        expect($id)->toMatch($pattern);
    }

    if ($shape['unique_in_step']) {
        expect(array_unique($ids))->toHaveCount(count($ids));
    }

    if ($responses) {
        expect(array_map(fn (ToolCall $call): string => $call->id, $calls))->toBe($shape['item_ids']);
    }

    // Replayed with each call answered: the next request is sent, carrying
    // every call and its result under the minted id.
    expect($shape['replay'])->toBe('sent');
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(2);

    /** @var HttpRequest $request */
    $request = $recorded[1][0];
    $body = $request->data();
    $sentCalls = [];
    $sentResults = [];

    foreach ($responses ? $body['input'] : $body['messages'] as $row) {
        foreach ($responses ? [$row] : (is_array($row['content'] ?? null) ? $row['content'] : []) as $block) {
            match ($block['type'] ?? null) {
                'function_call' => $sentCalls[] = $block['call_id'],
                'function_call_output' => $sentResults[] = $block['call_id'],
                'tool_use' => $sentCalls[] = $block['id'],
                'tool_result' => $sentResults[] = $block['tool_use_id'],
                default => null,
            };
        }

        if (! $responses) {
            array_push($sentCalls, ...array_column($row['tool_calls'] ?? [], 'id'));

            if (($row['role'] ?? null) === 'tool') {
                $sentResults[] = $row['tool_call_id'];
            }
        }
    }

    expect($sentCalls)->toBe($ids)
        ->and($sentResults)->toBe($ids);

    if ($responses) {
        $items = array_values(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
        expect(array_column($items, 'id'))->toBe($shape['item_ids']);
    }
})->with(mintedCases());
