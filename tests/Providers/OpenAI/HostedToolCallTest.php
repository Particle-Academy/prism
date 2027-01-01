<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderTool;

/**
 * @param  array<int, array<string, mixed>>  $output
 * @return array<string, mixed>
 */
function openAIAnswer(array $output): array
{
    return [
        'id' => 'resp_1',
        'model' => 'gpt-5.2',
        'status' => 'completed',
        'output' => $output,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ];
}

/**
 * @return array<string, mixed>
 */
function openAIMessage(string $text): array
{
    return [
        'id' => 'msg_1',
        'type' => 'message',
        'status' => 'completed',
        'role' => 'assistant',
        'content' => [['type' => 'output_text', 'annotations' => [], 'text' => $text]],
    ];
}

/**
 * @param  array<string, mixed>  $item
 */
function openAIStream(array $item): string
{
    return implode('', array_map(
        fn (array $event): string => 'data: '.json_encode($event)."\n\n",
        [
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5.2']],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => openAIAnswer([$item])],
        ],
    ));
}

dataset('hosted tool calls', [
    'image_generation_call',
    'web_search_call',
    'file_search_call',
    'code_interpreter_call',
    'mcp_call',
]);

dataset('other tool calls', [
    'computer_call',
    'local_shell_call',
    'shell_call',
    'apply_patch_call',
    'custom_tool_call',
    'tool_search_call',
    'some_new_call',
]);

beforeEach(function (): void {
    config()->set('prism.providers.openai.api_key', 'test-key');
});

it('ends a text request when the answer ends with a hosted tool call', function (string $type): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        ['id' => 'call_1', 'type' => $type, 'status' => 'completed'],
    ]))]);

    $response = Prism::text()
        ->using('openai', 'gpt-5.2')
        ->withPrompt('Draw a prism')
        ->withProviderTools([new ProviderTool('image_generation')])
        ->withMaxSteps(2)
        ->asText();

    Http::assertSentCount(1);

    expect($response->finishReason)->toBe(FinishReason::Stop)
        ->and($response->steps)->toHaveCount(1)
        ->and($response->steps[0]->providerToolCalls[0]->type)->toBe($type);
})->with('hosted tool calls');

it('ends a structured request when the answer ends with a hosted tool call', function (string $type): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        openAIMessage('{"city":"Detroit"}'),
        ['id' => 'call_1', 'type' => $type, 'status' => 'completed'],
    ]))]);

    $response = Prism::structured()
        ->using('openai', 'gpt-5.2')
        ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('city', 'The city')], ['city']))
        ->withPrompt('Which city?')
        ->withProviderTools([new ProviderTool('web_search')])
        ->withMaxSteps(2)
        ->asStructured();

    Http::assertSentCount(1);

    expect($response->finishReason)->toBe(FinishReason::Stop)
        ->and($response->structured)->toBe(['city' => 'Detroit']);
})->with('hosted tool calls');

it('ends a stream when the answer ends with a hosted tool call', function (string $type): void {
    Http::fake(['*' => Http::response(
        openAIStream(['id' => 'call_1', 'type' => $type, 'status' => 'completed']),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $events = collect(iterator_to_array(Prism::text()
        ->using('openai', 'gpt-5.2')
        ->withPrompt('Draw a prism')
        ->withProviderTools([new ProviderTool('image_generation')])
        ->withMaxSteps(2)
        ->asStream(), false));

    Http::assertSentCount(1);

    expect($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop);
})->with('hosted tool calls');

it('still continues after a function call that comes with a hosted tool call', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(openAIAnswer([
            ['id' => 'fc_1', 'call_id' => 'call_1', 'type' => 'function_call', 'status' => 'completed', 'name' => 'get_city', 'arguments' => '{}'],
            ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'],
        ]))
        ->push(openAIAnswer([openAIMessage('Detroit')])),
    ]);

    $response = Prism::text()
        ->using('openai', 'gpt-5.2')
        ->withPrompt('Which city?')
        ->withTools([Tool::as('get_city')->for('Get the city')->using(fn (): string => 'Detroit')])
        ->withProviderTools([new ProviderTool('web_search')])
        ->withMaxSteps(2)
        ->asText();

    Http::assertSentCount(2);

    expect($response->text)->toBe('Detroit')
        ->and($response->steps[0]->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->steps[0]->toolResults[0]->result)->toBe('Detroit');
});

it('sends no text request without a result after a call that Prism cannot answer', function (string $type): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        ['id' => 'call_1', 'call_id' => 'call_1', 'type' => $type, 'status' => 'completed'],
    ]))]);

    $response = Prism::text()
        ->using('openai', 'gpt-5.2')
        ->withPrompt('List the files')
        ->withProviderTools([new ProviderTool('shell')])
        ->withMaxSteps(2)
        ->asText();

    Http::assertSentCount(1);

    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->steps)->toHaveCount(1)
        ->and($response->toolCalls)->toBe([]);
})->with('other tool calls');

it('sends no structured request without a result after a call that Prism cannot answer', function (string $type): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        openAIMessage('{"city":"Detroit"}'),
        ['id' => 'call_1', 'call_id' => 'call_1', 'type' => $type, 'status' => 'completed'],
    ]))]);

    $response = Prism::structured()
        ->using('openai', 'gpt-5.2')
        ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('city', 'The city')], ['city']))
        ->withPrompt('Which city?')
        ->withProviderTools([new ProviderTool('shell')])
        ->withMaxSteps(2)
        ->asStructured();

    Http::assertSentCount(1);

    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->steps)->toHaveCount(1)
        ->and($response->structured)->toBe(['city' => 'Detroit']);
})->with('other tool calls');

it('sends no stream request without a result after a call that Prism cannot answer', function (string $type): void {
    Http::fake(['*' => Http::response(
        openAIStream(['id' => 'call_1', 'call_id' => 'call_1', 'type' => $type, 'status' => 'completed']),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $events = collect(iterator_to_array(Prism::text()
        ->using('openai', 'gpt-5.2')
        ->withPrompt('List the files')
        ->withProviderTools([new ProviderTool('shell')])
        ->withMaxSteps(2)
        ->asStream(), false));

    Http::assertSentCount(1);

    expect($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::ToolCalls);
})->with('other tool calls');

it('rejects a structured answer that holds only a hosted tool call', function (): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        ['id' => 'call_1', 'type' => 'web_search_call', 'status' => 'completed'],
    ]))]);

    Prism::structured()
        ->using('openai', 'gpt-5.2')
        ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('city', 'The city')], ['city']))
        ->withPrompt('Which city?')
        ->withProviderTools([new ProviderTool('web_search')])
        ->asStructured();
})->throws(PrismStructuredDecodingException::class);

it('returns a structured answer that holds only a call that Prism cannot answer', function (): void {
    Http::fake(['*' => Http::response(openAIAnswer([
        ['id' => 'call_1', 'call_id' => 'call_1', 'type' => 'computer_call', 'status' => 'completed'],
    ]))]);

    $response = Prism::structured()
        ->using('openai', 'gpt-5.2')
        ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('city', 'The city')], ['city']))
        ->withPrompt('Which city?')
        ->withProviderTools([new ProviderTool('computer')])
        ->withMaxSteps(2)
        ->asStructured();

    Http::assertSentCount(1);

    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->structured)->toBe([]);
});

/** The items a reply with this output is stored with, read from a text request and from a stream. */
function openAIStoredItems(array $output): array
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5.2']],
        ...array_map(fn (int $index, array $item): array => ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item], array_keys($output), $output),
        ['type' => 'response.completed', 'response' => openAIAnswer($output)],
    ];
    Http::fake(['*' => Http::sequence()
        ->push(openAIAnswer($output))
        ->push(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']),
    ]);
    $request = fn () => Prism::text()->using('openai', 'gpt-5.2')->withPrompt('Go')->withProviderTools([new ProviderTool('web_search')])->withMaxSteps(2);

    $text = $request()->asText()->steps[0]->additionalContent['output_items'] ?? [];
    $step = collect(iterator_to_array($request()->asStream(), false))->whereInstanceOf(StepFinishEvent::class)->sole();
    Http::assertSentCount(2);

    return [array_column($text, 'id'), array_column($step->additionalContent['output_items'] ?? [], 'id')];
}

it('stores reasoning only with what it led to', function (array $types, array $stored): void {
    $items = [
        'reasoning' => ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []],
        'hosted' => ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'],
        'message' => openAIMessage('Detroit'),
    ];

    expect(openAIStoredItems(array_map(fn (string $type): array => $items[$type], $types)))->toBe([$stored, $stored]);
})->with([
    'a hosted call alone' => [['reasoning', 'hosted'], []],
    'a hosted call and then a message' => [['reasoning', 'hosted', 'message'], ['rs_1', 'msg_1']],
    'a message and then a hosted call' => [['reasoning', 'message', 'hosted'], ['rs_1', 'msg_1']],
]);

it('sends reasoning, a hosted call and a message on as reasoning and message', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(openAIAnswer([['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []], ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'], openAIMessage('Detroit')]))
        ->push(openAIAnswer([openAIMessage('Yes')])),
    ]);
    $request = fn () => Prism::text()->using('openai', 'gpt-5.2');
    $first = $request()->withPrompt('Which city?')->asText();
    $request()->withMessages([...$first->messages, new UserMessage('Sure?')])->asText();

    $input = Http::recorded()[1][0]->data()['input'];

    expect(array_map(fn (array $item): string => $item['type'] ?? $item['role'], $input))->toBe(['user', 'reasoning', 'message', 'user'])
        ->and([$input[1]['id'], $input[2]['id']])->toBe(['rs_1', 'msg_1']);
});

/**
 * The finish reasons a text request, a stream and a structured request end with for a reply with this output.
 *
 * @return list<FinishReason|string>
 */
function openAIEndsOf(array $output): array
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5.2']],
        ...array_map(fn (int $index, array $item): array => ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item], array_keys($output), $output),
        ['type' => 'response.completed', 'response' => openAIAnswer($output)],
    ];
    Http::swap(new Factory);
    Http::fake(['*' => Http::sequence()
        ->push(openAIAnswer($output))
        ->push(implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream'])
        ->push(openAIAnswer($output)),
    ]);
    $set = fn ($request) => $request->using('openai', 'gpt-5.2')->withPrompt('Go')->withProviderTools([new ProviderTool('web_search')])->withMaxSteps(3);

    $ends = [
        $set(Prism::text())->asText()->finishReason,
        collect(iterator_to_array($set(Prism::text())->asStream(), false))->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason,
    ];

    try {
        $ends[] = $set(Prism::structured())->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('city', 'The city')], ['city']))->asStructured()->finishReason;
    } catch (PrismStructuredDecodingException) {
        $ends[] = 'no document';
    }

    Http::assertSentCount(3);

    return $ends;
}

it('ends with tool calls when a hosted tool call follows a call that Prism cannot answer', function (string $type): void {
    $call = ['id' => 'call_1', 'call_id' => 'call_1', 'type' => $type, 'status' => 'completed'];
    $hosted = ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'];
    $reasoning = ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []];
    $calls = [FinishReason::ToolCalls, FinishReason::ToolCalls, FinishReason::ToolCalls];

    expect(openAIEndsOf([$call, $hosted]))->toBe($calls)
        ->and(openAIEndsOf([openAIMessage('{"city":"Detroit"}'), $call, $reasoning, $hosted, [...$hosted, 'id' => 'ws_2']]))->toBe($calls);
})->with('other tool calls');

it('ends with tool calls when a hosted tool call follows a request for an approval', function (): void {
    expect(openAIEndsOf([
        ['id' => 'mcpr_1', 'type' => 'mcp_approval_request', 'name' => 'roll', 'arguments' => '{}', 'server_label' => 's'],
        ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'],
    ]))->toBe([FinishReason::ToolCalls, FinishReason::ToolCalls, FinishReason::ToolCalls]);
});

it('ends with stop when nothing is left to answer', function (array $output): void {
    $ends = openAIEndsOf($output);

    expect([$ends[0], $ends[1]])->toBe([FinishReason::Stop, FinishReason::Stop])
        ->and($ends[2])->not->toBe(FinishReason::ToolCalls);
})->with(function (): array {
    $call = ['id' => 'call_1', 'call_id' => 'call_1', 'type' => 'shell_call', 'status' => 'completed'];
    $hosted = ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'];

    return [
        'a message after the call' => [[$call, openAIMessage('{"city":"Detroit"}')]],
        'a message, then a hosted call' => [[$call, openAIMessage('{"city":"Detroit"}'), $hosted]],
        'the result of the call stands beside it' => [[$call, ['id' => 'out_1', 'call_id' => 'call_1', 'type' => 'shell_call_output', 'status' => 'completed'], $hosted]],
        'a tool search that OpenAI ran' => [[['id' => 'ts_1', 'call_id' => null, 'type' => 'tool_search_call', 'status' => 'completed'], ['id' => 'ts_2', 'call_id' => null, 'type' => 'tool_search_output', 'status' => 'completed'], $hosted]],
        'a call that failed' => [[[...$call, 'status' => 'failed'], $hosted]],
    ];
});

it('stores no reasoning that led only to a call that Prism cannot answer', function (): void {
    expect(openAIStoredItems([
        ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []],
        ['id' => 'call_1', 'call_id' => 'call_1', 'type' => 'computer_call', 'status' => 'completed'],
        ['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'],
    ]))->toBe([[], []]);
});
