<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/*
 * One model response that carries two calls under one id cannot say which
 * result answers which call. It is refused with `duplicate_tool_call_id`
 * when it is received: before any tool runs, and before a second request is
 * sent. The id is the one the model gave the call: on Responses, its call_id.
 * Renaming a repeated id applies only to replaying stored history.
 *
 * Driven through Prism::text(), Prism::structured() and asStream() over faked
 * HTTP, offline.
 */

/**
 * The two calls of one response, as [item id, call id, tool name, key].
 *
 * @return array<string, array{0: string, 1: list<array{0: string, 1: string, 2: string, 3: string}>}>
 */
function oneResponseRepeatShapes(): array
{
    return [
        'anthropic, one name' => ['anthropic', [['call_r', 'call_r', 'first_tool', 'a'], ['call_r', 'call_r', 'first_tool', 'b']]],
        'anthropic, two names' => ['anthropic', [['call_r', 'call_r', 'first_tool', 'a'], ['call_r', 'call_r', 'second_tool', 'b']]],
        'responses, one item id and call_id' => ['openai', [['fc_r', 'call_r', 'first_tool', 'a'], ['fc_r', 'call_r', 'first_tool', 'b']]],
        'responses, distinct item ids under one call_id' => ['openai', [['fc_1', 'call_r', 'first_tool', 'a'], ['fc_2', 'call_r', 'first_tool', 'b']]],
        'responses, two names' => ['openai', [['fc_1', 'call_r', 'first_tool', 'a'], ['fc_2', 'call_r', 'second_tool', 'b']]],
        'chat completions, one name' => ['openai-chat', [['call_r', 'call_r', 'first_tool', 'a'], ['call_r', 'call_r', 'first_tool', 'b']]],
        'chat completions, two names' => ['openai-chat', [['call_r', 'call_r', 'first_tool', 'a'], ['call_r', 'call_r', 'second_tool', 'b']]],
    ];
}

/**
 * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $calls
 */
function oneResponseRepeatBody(string $provider, array $calls): string
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    return json_encode(match ($provider) {
        'anthropic' => ['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => $usage,
            'content' => array_map(fn (array $c): array => ['type' => 'tool_use', 'id' => $c[0], 'name' => $c[2], 'input' => ['key' => $c[3]]], $calls)],
        'openai' => ['id' => 'r1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function_call', 'status' => 'completed', 'call_id' => $c[1], 'name' => $c[2], 'arguments' => json_encode(['key' => $c[3]])], $calls)],
        default => ['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
                'tool_calls' => array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[2], 'arguments' => json_encode(['key' => $c[3]])]], $calls)]]]],
    });
}

/**
 * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $calls
 */
function oneResponseRepeatStream(string $provider, array $calls): string
{
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
    $named = fn (array $events): string => implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($provider === 'anthropic') {
        $events = [['type' => 'message_start', 'message' => ['id' => 'm1', 'model' => 'm', 'role' => 'assistant', 'content' => [], 'usage' => $usage]]];
        foreach ($calls as $index => $c) {
            $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $c[0], 'name' => $c[2], 'input' => (object) []]];
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode(['key' => $c[3]])]];
            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }
        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 1]];
        $events[] = ['type' => 'message_stop'];

        return $named($events);
    }

    if ($provider === 'openai') {
        $items = array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function_call', 'call_id' => $c[1], 'name' => $c[2], 'arguments' => json_encode(['key' => $c[3]]), 'status' => 'completed'], $calls);
        $events = [['type' => 'response.created', 'response' => ['id' => 'r1', 'model' => 'm']]];
        foreach ($items as $index => $item) {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'arguments' => '']];
            $events[] = ['type' => 'response.function_call_arguments.delta', 'output_index' => $index, 'item_id' => $item['id'], 'delta' => $item['arguments']];
            $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item['id'], 'arguments' => $item['arguments']];
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }
        $events[] = ['type' => 'response.completed', 'response' => ['id' => 'r1', 'model' => 'm', 'status' => 'completed', 'output' => $items, 'usage' => $usage]];

        return $sse($events);
    }

    $line = fn (array $choice): string => 'data: '.json_encode(['id' => 'c1', 'model' => 'm', 'choices' => [$choice]])."\n\n";
    $toolCalls = array_map(fn (array $c, int $index): array => ['index' => $index, 'id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[2], 'arguments' => json_encode(['key' => $c[3]])]], $calls, array_keys($calls));

    return $line(['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => $toolCalls], 'finish_reason' => null])
        .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => 'tool_calls'])."data: [DONE]\n\n";
}

/**
 * @param  list<string>  $ran
 * @return list<\Prism\Prism\Tool>
 */
function oneResponseRepeatTools(array &$ran): array
{
    $tools = [];

    foreach (['first_tool', 'second_tool'] as $name) {
        $tools[] = Tool::as($name)->for("Tool {$name}")->withStringParameter('key', 'Key')
            ->using(function (string $key) use (&$ran, $name): string {
                $ran[] = "{$name}:{$key}";

                return 'ok';
            });
    }

    return $tools;
}

beforeEach(function (): void {
    foreach (['anthropic', 'openai'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'not-a-key');
    }
    Http::preventStrayRequests();
});

it('refuses one response whose calls repeat an id before any tool runs and before a second request', function (string $path, string $provider, array $calls): void {
    config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
    $using = $provider === 'openai-chat' ? 'openai' : $provider;
    $body = $path === 'stream' ? oneResponseRepeatStream($provider, $calls) : oneResponseRepeatBody($provider, $calls);
    $headers = $path === 'stream' ? ['Content-Type' => 'text/event-stream'] : ['Content-Type' => 'application/json'];
    Http::fake(['*' => Http::sequence()->push($body, 200, $headers)->whenEmpty(Http::response('{}', 500))]);
    $ran = [];
    $code = null;

    try {
        if ($path === 'structured') {
            Prism::structured()->using($using, 'm')->withTools(oneResponseRepeatTools($ran))->withMaxSteps(3)
                ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('answer', 'The answer')], ['answer']))
                ->withPrompt('Go')->asStructured();
        } elseif ($path === 'stream') {
            iterator_to_array(Prism::text()->using($using, 'm')->withTools(oneResponseRepeatTools($ran))->withMaxSteps(3)->withPrompt('Go')->asStream(), false);
        } else {
            Prism::text()->using($using, 'm')->withTools(oneResponseRepeatTools($ran))->withMaxSteps(3)->withPrompt('Go')->asText();
        }
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('duplicate_tool_call_id')
        ->and($ran)->toBe([])
        ->and(Http::recorded())->toHaveCount(1);
})->with(function (): array {
    $rows = [];

    foreach (['text', 'structured', 'stream'] as $path) {
        foreach (oneResponseRepeatShapes() as $label => [$provider, $calls]) {
            // Structured output over Chat Completions sends no tools, so it
            // runs no call a response could carry.
            if ($path === 'structured' && $provider === 'openai-chat') {
                continue;
            }

            $rows["{$path}, {$label}"] = [$path, $provider, $calls];
        }
    }

    return $rows;
});

it('sends no tools on structured output over Chat Completions, so no reply there runs a call', function (): void {
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::fake(['*' => Http::response(json_encode(['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{"answer":"x"}']]]]))]);
    $ran = [];

    Prism::structured()->using('openai', 'm')->withTools(oneResponseRepeatTools($ran))->withMaxSteps(3)
        ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withPrompt('Go')->asStructured();

    $body = json_decode((string) Http::recorded()->first()[0]->body(), true);

    expect(Http::recorded())->toHaveCount(1)
        ->and($body)->not->toHaveKey('tools')
        ->and($body)->not->toHaveKey('tool_choice')
        ->and($body)->not->toHaveKey('parallel_tool_calls');
});
