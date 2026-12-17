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

/*
|--------------------------------------------------------------------------
| Responses: stored output items and the message's tool calls
|--------------------------------------------------------------------------
|
| A call the message holds but its stored output items do not is sent after
| them, never left out; the stored item keeps the provider's id and the
| appended call is the one renamed. A result that names a call of the
| request under a different call id is refused before anything is sent.
| Judged on the bytes sent, through Prism::text().
|
*/

/** @return array{0: ?array<int, mixed>, 1: ?PrismException} */
function rscSend(array $messages): array
{
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-5',
        'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'ok']]]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
    ])]);

    $error = null;

    try {
        Prism::text()->using('openai', 'gpt-5')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true)['input'], $error];
}

const RSC_STORED = ['type' => 'function_call', 'id' => 'x', 'call_id' => 'call_0', 'name' => 'probe', 'arguments' => '{"q":"0"}', 'status' => 'completed'];
const RSC_APPENDED = ['id' => 'fc_a', 'call_id' => 'x_1', 'type' => 'function_call', 'name' => 'other', 'arguments' => '{"q":"a"}'];

function rscAssistant(bool $appendedFirst): AssistantMessage
{
    $calls = [new ToolCall('fc_a', 'other', ['q' => 'a'], 'x'), new ToolCall('fc_0', 'probe', ['q' => '0'], 'call_0')];

    return new AssistantMessage('', $appendedFirst ? $calls : array_reverse($calls), ['output_items' => [RSC_STORED]]);
}

it('sends a call its stored output items do not hold, after them, renamed when its id is taken', function (): void {
    [$input, $error] = rscSend([new UserMessage('go'), rscAssistant(true)]);

    expect($error)->toBeNull()
        ->and(json_encode(array_slice($input, 1)))->toBe(json_encode([RSC_STORED, RSC_APPENDED]));
});

it('pairs each result with its call when a call was appended to stored output items', function (bool $appendedFirst): void {
    $results = [new ToolResult('fc_a', 'other', ['q' => 'a'], 'ok a', 'x'), new ToolResult('fc_0', 'probe', ['q' => '0'], 'ok 0', 'call_0')];

    [$input, $error] = rscSend([
        new UserMessage('go'),
        rscAssistant($appendedFirst),
        new ToolResultMessage($appendedFirst ? $results : array_reverse($results)),
    ]);

    $outputs = array_column(array_filter($input ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');

    expect($error)->toBeNull()
        ->and(json_encode(array_slice($input, 1, 2)))->toBe(json_encode([RSC_STORED, RSC_APPENDED]))
        ->and($outputs)->toBe($appendedFirst ? ['x_1' => 'ok a', 'call_0' => 'ok 0'] : ['call_0' => 'ok 0', 'x_1' => 'ok a']);
})->with(['appended first' => [true], 'held first' => [false]]);

it('refuses a result that names a call under a different call id', function (): void {
    [$input, $error] = rscSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_1')]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok a', 'call_other')]),
    ]);

    expect($input)->toBeNull()
        ->and($error)->toBeInstanceOf(PrismException::class)
        ->and($error?->errorCode())->toBe('unresolved_tool_result');
});

it('sends a result whose call id is one of several its call id names', function (): void {
    [$input, $error] = rscSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_1'), new ToolCall('fc_1', 'probe', ['q' => 'b'], 'call_2')]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'b'], 'ok b', 'call_2'), new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok a', 'call_1')]),
    ]);

    expect($error)->toBeNull()
        ->and(array_column(array_slice($input, 3), 'call_id'))->toBe(['call_2', 'call_1']);
});
