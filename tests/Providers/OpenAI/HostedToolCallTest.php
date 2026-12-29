<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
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
