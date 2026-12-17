<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| A resumed step records its results in the order of its calls
|--------------------------------------------------------------------------
|
| When a step repeats a call id, a call that ran in the provider step has
| its result recorded before the decisions arrive, and a gated call's
| result is added on resume. Results that share an id answer their calls
| in order, so the resume records the step's results in call order, each
| placed by its id and, where the id repeats, its tool name. Where the
| name does not single out one call, the order recorded is kept, and a
| result that then contradicts its call is refused before sending.
|
*/

/** @return array{0: ?array<int, mixed>, 1: ?PrismException} */
function rcoResume(array $history): array
{
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-5',
        'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'ok']]]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
    ])]);

    $tools = [
        Tool::as('gate_x')->for('Gated')->withStringParameter('token', 'Token')->using(fn (string $token): string => "ran:{$token}")->requiresApproval(),
        Tool::as('free_x')->for('Free')->withStringParameter('token', 'Token')->using(fn (string $token): string => "ran:{$token}"),
    ];

    $error = null;

    try {
        Prism::text()->using('openai', 'gpt-5')->withTools($tools)->withMaxSteps(3)->withMessages($history)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true)['input'], $error];
}

it('records a resumed step\'s results in call order when a call id repeats', function (): void {
    [$input, $error] = rcoResume([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c', 'gate_x', ['token' => 't2']), new ToolCall('c', 'free_x', ['token' => 't3'])], [], [
            new ToolApprovalRequest('apr_0', 'c', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        ]),
        new ToolResultMessage([new ToolResult('c', 'free_x', ['token' => 't3'], 'prior:t3')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_0', true)]),
    ]);

    $outputs = array_values(array_filter($input ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

    expect($error)->toBeNull()
        ->and(array_column($outputs, 'call_id'))->toBe(['c', 'c_1'])
        ->and($outputs[1]['output'])->toBe('prior:t3');
});

it('keeps the recorded order when the tool name does not single out a call, and refuses the contradiction', function (): void {
    [$input, $error] = rcoResume([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c', 'free_x', ['token' => 't2']), new ToolCall('c', 'free_x', ['token' => 't3']), new ToolCall('d', 'gate_x', ['token' => 't4'])], [], [
            new ToolApprovalRequest('apr_0', 'd', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        ]),
        new ToolResultMessage([new ToolResult('c', 'free_x', ['token' => 't3'], 'prior:t3'), new ToolResult('c', 'free_x', ['token' => 't2'], 'prior:t2')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_0', true)]),
    ]);

    expect($input)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
});

it('leaves a step whose call ids are distinct in the order recorded', function (): void {
    [$input, $error] = rcoResume([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 't1']), new ToolCall('b', 'free_x', ['token' => 't2'])], [], [
            new ToolApprovalRequest('apr_0', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        ]),
        new ToolResultMessage([new ToolResult('b', 'free_x', ['token' => 't2'], 'prior:t2')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_0', true)]),
    ]);

    $outputs = array_values(array_filter($input ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

    expect($error)->toBeNull()
        ->and(array_column($outputs, 'call_id'))->toBe(['b', 'a']);
});
