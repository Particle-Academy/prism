<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;

/*
|--------------------------------------------------------------------------
| A tool call received without an id is given one when it is received
|--------------------------------------------------------------------------
|
| A reply whose tool call has no id, or an empty one, gets a fresh id for
| that provider as it is parsed, in the provider's id format, the same rule
| the streaming parse applies. The minted id is kept like any provider id:
| the call is stored, answered and sent back under it.
|
*/

/** @return array<string, string> label => the id format a minted id must match */
function receivedIdFormats(): array
{
    return [
        'openai-chat' => '/\Aopenai_[0-9A-Z]{26}\z/',
        'azure' => '/\Aazure_[0-9A-Z]{26}\z/',
        'groq' => '/\Agroq_[0-9A-Z]{26}\z/',
        'mistral' => '/\A[a-zA-Z0-9]{9}\z/',
        'openrouter' => '/\Aopenrouter_[0-9A-Z]{26}\z/',
        'requesty' => '/\Arequesty_[0-9A-Z]{26}\z/',
        'deepseek' => '/\Adeepseek_[0-9A-Z]{26}\z/',
        'qwen' => '/\Aqwen_[0-9A-Z]{26}\z/',
        'xai' => '/\Axai_[0-9A-Z]{26}\z/',
        'z' => '/\Az_[0-9A-Z]{26}\z/',
        'ollama' => '/\Aollama_[0-9A-Z]{26}\z/',
        'anthropic' => '/\Aanthropic_[0-9A-Z]{26}\z/',
        'openai' => '/\Aopenai_[0-9A-Z]{26}\z/',
    ];
}

function receivedIdConfigure(string $label): string
{
    config()->set('prism.providers.openai.api_format', $label === 'openai-chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://azure.test/openai');

    foreach (['openai', 'anthropic', 'groq', 'mistral', 'openrouter', 'requesty', 'deepseek', 'qwen', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.$name.api_key", 'fake');
    }

    Http::preventStrayRequests();

    return $label === 'openai-chat' ? 'openai' : $label;
}

/**
 * The provider's non-streaming reply holding one call to `probe`, with its
 * id absent or set to $id, then a text reply.
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function receivedIdReplies(string $label, ?string $id): array
{
    $withId = fn (array $call, string $key = 'id'): array => $id === null ? $call : [$key => $id, ...$call];
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    $chat = fn (array $message, string $finish): array => ['id' => 'c1', 'model' => 'm', 'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]], 'usage' => $usage];
    $qwen = fn (array $message, string $finish): array => ['request_id' => 'r1', 'output' => ['choices' => [['message' => $message, 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $call = $withId(['type' => 'function', 'function' => ['name' => 'probe', 'arguments' => '{"q":"a"}']]);

    return match ($label) {
        'anthropic' => [
            ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [$withId(['type' => 'tool_use', 'name' => 'probe', 'input' => ['q' => 'a']])], 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        ],
        'openai' => [
            ['id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [$withId(['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'probe', 'arguments' => '{"q":"a"}', 'status' => 'completed'])], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]],
            ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'done']]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]],
        ],
        'ollama' => [
            ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [$withId(['function' => ['name' => 'probe', 'arguments' => ['q' => 'a']]])]], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1],
            ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1],
        ],
        'qwen' => [
            $qwen(['role' => 'assistant', 'content' => '', 'tool_calls' => [$call]], 'tool_calls'),
            $qwen(['role' => 'assistant', 'content' => 'done'], 'stop'),
        ],
        default => [
            $chat(['role' => 'assistant', 'content' => '', 'tool_calls' => [$call]], 'tool_calls'),
            $chat(['role' => 'assistant', 'content' => 'done'], 'stop'),
        ],
    };
}

/** @return list<string> every id the second request sends for the call and its result */
function receivedIdSentBack(string $label): array
{
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(2);

    /** @var HttpRequest $request */
    $request = $recorded[1][0];
    $body = $request->data();

    return match ($label) {
        'anthropic' => array_values(array_filter(array_map(
            fn (array $block): ?string => $block['id'] ?? $block['tool_use_id'] ?? null,
            array_merge(...array_map(fn (array $message): array => is_array($message['content']) ? $message['content'] : [], $body['messages'])),
        ))),
        'openai' => array_values(array_filter(array_map(fn (array $item): ?string => $item['call_id'] ?? null, $body['input']))),
        'ollama' => [],
        default => array_values(array_filter(array_merge(...array_map(
            fn (array $message): array => [...array_column($message['tool_calls'] ?? [], 'id'), $message['tool_call_id'] ?? null],
            $body['messages'] ?? $body['input']['messages'] ?? [],
        )))),
    };
}

it('gives a call received without an id a fresh id in the provider format, and sends it back', function (string $label, ?string $id): void {
    $provider = receivedIdConfigure($label);
    [$first, $second] = receivedIdReplies($label, $id);
    Http::fake(['*' => Http::sequence()->push($first)->push($second)]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran '.$q);

    $response = Prism::text()->using($provider, 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();

    $minted = $response->steps[0]->toolCalls[0]->id;

    expect($minted)->toMatch(receivedIdFormats()[$label])
        ->and($response->steps[0]->toolResults[0]->toolCallId)->toBe($minted)
        ->and($response->text)->toBe('done');

    // Responses pairs by call_id, which the reply carried: only the item id
    // was missing.
    $sentBack = receivedIdSentBack($label);
    $expected = match ($label) {
        'openai' => ['call_1', 'call_1'],
        'ollama' => [],
        default => [$minted, $minted],
    };

    expect($sentBack)->toBe($expected);
})->with(array_keys(receivedIdFormats()))->with([
    'absent' => [null],
    'empty' => [''],
]);

it('gives each of two calls received without ids its own id', function (): void {
    receivedIdConfigure('groq');
    $call = ['type' => 'function', 'function' => ['name' => 'probe', 'arguments' => '{"q":"a"}']];
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    Http::fake(['*' => Http::sequence()
        ->push(['id' => 'c1', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [$call, $call]], 'finish_reason' => 'tool_calls']], 'usage' => $usage])
        ->push(['id' => 'c2', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => $usage])]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran');

    $response = Prism::text()->using('groq', 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();
    $ids = array_map(fn (ToolCall $call): string => $call->id, $response->steps[0]->toolCalls);

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->not->toBe($ids[1]);
});

it('keeps an id the provider sent', function (string $label): void {
    $provider = receivedIdConfigure($label);
    [$first, $second] = receivedIdReplies($label, 'call_given');
    Http::fake(['*' => Http::sequence()->push($first)->push($second)]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran');

    $response = Prism::text()->using($provider, 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();

    expect($response->steps[0]->toolCalls[0]->id)->toBe('call_given');
})->with(['openai-chat', 'groq', 'anthropic', 'openai', 'ollama']);

/**
 * A Responses reply whose function call has item id fc_1 and its call_id
 * absent or set to $callId, then a text reply; streamed or not.
 *
 * @return array{0: mixed, 1: mixed}
 */
function receivedCallIdReplies(?string $callId, bool $stream): array
{
    $call = ['id' => 'fc_1', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"a"}', 'status' => 'completed', ...($callId === null ? [] : ['call_id' => $callId])];
    $message = ['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'done']]];
    $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2];

    if (! $stream) {
        return [
            ['id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [$call], 'usage' => $usage],
            ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [$message], 'usage' => $usage],
        ];
    }

    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));

    return [
        $sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{"q":"a"}'],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{"q":"a"}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$call], 'usage' => $usage]],
        ]),
        $sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'm']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$message, 'content' => []]],
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'item_id' => 'msg_1', 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_2', 'model' => 'm', 'status' => 'completed', 'output' => [$message], 'usage' => $usage]],
        ]),
    ];
}

it('gives a Responses call received without a call_id a fresh one, and sends it back', function (?string $callId, bool $stream): void {
    receivedIdConfigure('openai');
    [$first, $second] = receivedCallIdReplies($callId, $stream);
    Http::fake(['*' => Http::sequence()
        ->push($first, 200, $stream ? ['Content-Type' => 'text/event-stream'] : [])
        ->push($second, 200, $stream ? ['Content-Type' => 'text/event-stream'] : [])]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran '.$q);
    $pending = Prism::text()->using('openai', 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3);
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

    expect($calls)->toHaveCount(1);
    $minted = $calls[0]->resultId;

    expect($minted)->toMatch('/\Aopenai_[0-9A-Z]{26}\z/')
        ->and($calls[0]->id)->toBe('fc_1');

    /** @var HttpRequest $request */
    $request = Http::recorded()[1][0];
    $items = array_values(array_filter($request->data()['input'], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)));

    expect(array_column($items, 'call_id'))->toBe([$minted, $minted])
        ->and($items[0]['id'])->toBe('fc_1');
})->with([
    'absent' => [null],
    'empty' => [''],
])->with([
    'not streamed' => [false],
    'streamed' => [true],
]);

// Two Responses calls in one reply, both without an item id: each is given
// its own, and the wire carries none, pairing them by their call_ids.
it('gives parallel Responses calls received without item ids distinct ids', function (): void {
    receivedIdConfigure('openai');
    $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2];
    $call = fn (string $callId, string $q): array => ['type' => 'function_call', 'call_id' => $callId, 'name' => 'probe', 'arguments' => json_encode(['q' => $q]), 'status' => 'completed'];
    Http::fake(['*' => Http::sequence()
        ->push(['id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [$call('call_1', 'a'), $call('call_2', 'b')], 'usage' => $usage])
        ->push(['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'done']]]], 'usage' => $usage])]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ran '.$q);
    $response = Prism::text()->using('openai', 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();

    $ids = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $response->steps[0]->toolCalls);

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toMatch('/\Aopenai_[0-9A-Z]{26}\z/')
        ->and($ids[1])->toMatch('/\Aopenai_[0-9A-Z]{26}\z/')
        ->and($ids[0])->not->toBe($ids[1]);

    $input = Http::recorded()[1][0]->data()['input'];
    $calls = array_values(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
    $outputs = array_column(array_values(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output')), 'output', 'call_id');

    expect(array_column($calls, 'call_id'))->toBe(['call_1', 'call_2'])
        ->and(array_column($calls, 'id'))->toBe([])
        ->and($outputs)->toBe(['call_1' => 'ran a', 'call_2' => 'ran b']);
});

// A call_id or item id that is not text is not a missing one: nothing could
// pair by it. Refused before any tool runs, as on the streamed path.
it('refuses a complete Responses reply whose call_id or item id is not text', function (mixed $callId, mixed $itemId, string $message): void {
    receivedIdConfigure('openai');
    $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2];
    Http::fake(['*' => Http::response(['id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'm', 'output' => [
        ['type' => 'function_call', 'id' => $itemId, 'call_id' => $callId, 'name' => 'probe', 'arguments' => '{"q":"a"}', 'status' => 'completed'],
    ], 'usage' => $usage])]);

    $ran = 0;
    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'ran';
    });

    $error = null;

    try {
        Prism::text()->using('openai', 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error?->code())->toBe('invalid_tool_call_id')
        ->and($error?->getMessage())->toBe($message)
        ->and($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(1);
})->with([
    'a call_id that is a number' => [123, 'fc_1', 'OpenAI function call at output index 0 requires a non-empty provider call_id.'],
    'a call_id that is a list' => [['x'], 'fc_1', 'OpenAI function call at output index 0 requires a non-empty provider call_id.'],
    'an item id that is a number' => ['call_1', 77, 'OpenAI function call at output index 0 has an item id that is not text.'],
]);
