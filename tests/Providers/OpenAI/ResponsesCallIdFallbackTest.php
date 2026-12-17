<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/*
|--------------------------------------------------------------------------
| A Responses call_id is never sent as null
|--------------------------------------------------------------------------
|
| A call without a result id is sent with its own id as its call_id, and a
| result without one takes its call's. With no id to send, the request is
| refused before anything goes out.
|
*/

/**
 * @param  list<mixed>  $messages
 * @return array{0: array<string, mixed>|null, 1: Throwable|null}
 */
function sendResponsesThread(array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $error = null;

    try {
        Prism::text()->using('openai', 'm')->withMessages($messages)->asText();
    } catch (Throwable $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true), $error];
}

/**
 * @param  array<string, mixed>  $body
 * @return list<array{0: string, 1: mixed}>
 */
function callIdsOf(array $body): array
{
    return array_values(array_map(
        fn (array $item): array => [$item['type'], $item['call_id'] ?? 'MISSING'],
        array_filter($body['input'], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)),
    ));
}

it('sends a call without a result id under its own id, and its result with it', function (): void {
    [$body] = sendResponsesThread([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'])]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok')]),
    ]);

    expect(callIdsOf($body))->toBe([['function_call', 'fc_1'], ['function_call_output', 'fc_1']]);
});

it('gives a result without a result id its call\'s call_id', function (): void {
    [$body] = sendResponsesThread([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_9')]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok')]),
    ]);

    expect(callIdsOf($body))->toBe([['function_call', 'call_9'], ['function_call_output', 'call_9']]);
});

it('keeps a call_id the call and result already carry', function (): void {
    [$body] = sendResponsesThread([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_1')]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok', 'call_1')]),
    ]);

    expect(callIdsOf($body))->toBe([['function_call', 'call_1'], ['function_call_output', 'call_1']]);
});

it('refuses before sending when a call or a result has no id at all', function (array $messages): void {
    [$body, $error] = sendResponsesThread($messages);

    expect($body)->toBeNull()
        ->and($error)->toBeInstanceOf(PrismException::class)
        ->and($error?->errorCode())->toBe('invalid_tool_call_id');
})->with([
    'a call' => [[
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'probe', ['q' => 'a'])]),
    ]],
    'a result' => [[
        new UserMessage('go'),
        new ToolResultMessage([new ToolResult('', 'probe', ['q' => 'a'], 'ok')]),
    ]],
]);
