<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * No refusal ever follows an approved tool that has run: a resume the request
 * builder would refuse is refused before anything runs, so a retry of it
 * runs nothing either. Each case runs a resume twice and counts the tool's
 * runs and the requests sent.
 */

function preflightResponsesText(): array
{
    return [
        'id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
        'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

function preflightAnthropicText(): array
{
    return ['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

function preflightAnthropicToolUse(string $id): array
{
    return ['id' => 'msg_t', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => 'gate_x', 'input' => ['token' => 'a']]], 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

function preflightGeminiText(): array
{
    return ['candidates' => [['content' => ['parts' => [['text' => 'ok']], 'role' => 'model'], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2], 'modelVersion' => 'm'];
}

function preflightTool(int &$ran, bool $gated = true): \Prism\Prism\Tool
{
    $tool = Tool::as('gate_x')->for('Gate')->withStringParameter('token', 'Token')->using(function (string $token) use (&$ran): string {
        $ran++;

        return 'ran:'.$token;
    });

    return $gated ? $tool->requiresApproval() : $tool;
}

/**
 * @param  list<mixed>  $messages
 * @param  list<SystemMessage>  $system
 */
function preflightResume(string $provider, string $path, array $messages, int &$ran, array $system = []): ?string
{
    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    $pending->withTools([preflightTool($ran)])->withMaxSteps(3)->withMessages($messages);

    if ($system !== []) {
        $pending->withSystemPrompts($system);
    }

    try {
        match ($path) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        return $e->code() ?? 'refused';
    }

    return null;
}

/**
 * @param  list<mixed>  $messages
 * @param  list<SystemMessage>  $system
 */
function preflightExpectNothingRuns(string $provider, string $path, array $messages, array $system = []): void
{
    Http::preventStrayRequests();
    $ran = 0;

    $first = preflightResume($provider, $path, $messages, $ran, $system);
    $ranFirst = $ran;
    $retry = preflightResume($provider, $path, $messages, $ran, $system);

    expect($first)->not->toBeNull()
        ->and($ranFirst)->toBe(0)
        ->and($retry)->toBe($first)
        ->and($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(0);
}

it('refuses before any tool runs: a head result holds the call_id an approved call will be answered under (OpenAI Responses)', function (string $path): void {
    Http::fake(['*' => Http::response(preflightResponsesText())]);

    preflightExpectNothingRuns('openai', $path, [
        new ToolResultMessage([new ToolResult('fc_a', 'gate_x', ['token' => 'h'], 'held', 'call_Y')]),
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_b', 'gate_x', ['token' => 'n1'], 'call_Y')], [], [new ToolApprovalRequest('apr_1', 'fc_b', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);
})->with(['text', 'structured', 'stream']);

it('refuses before any tool runs: a stored server tool result names the approved call (Anthropic)', function (string $path): void {
    Http::fake(['*' => Http::response(preflightAnthropicText())]);

    preflightExpectNothingRuns('anthropic', $path, [
        new UserMessage('go'),
        new AssistantMessage('searched', [], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'q']]],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'toolu_G', 'content' => []]],
        ]),
        new UserMessage('next'),
        new AssistantMessage('', [new ToolCall('toolu_G', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_1', 'toolu_G', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);
})->with(['text', 'structured', 'stream']);

it('refuses before any tool runs: a system message in the messages (Anthropic)', function (string $path): void {
    Http::fake(['*' => Http::response(preflightAnthropicText())]);

    preflightExpectNothingRuns('anthropic', $path, [
        new SystemMessage('be nice'),
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_G', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_1', 'toolu_G', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);
})->with(['text', 'structured', 'stream']);

it('refuses before any tool runs: two system prompts (Gemini)', function (string $path): void {
    Http::fake(['*' => Http::response(preflightGeminiText())]);

    preflightExpectNothingRuns('gemini', $path, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('gate_x', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_1', 'gate_x', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ], [new SystemMessage('a'), new SystemMessage('b')]);
})->with(['text', 'structured']);

it('runs an approved call of a resume the builder accepts, once', function (): void {
    Http::fake(['*' => Http::response(preflightAnthropicText())]);
    Http::preventStrayRequests();
    $ran = 0;

    $code = preflightResume('anthropic', 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_G', 'gate_x', ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_1', 'toolu_G', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ], $ran);

    expect($code)->toBeNull()
        ->and($ran)->toBe(1)
        ->and(Http::recorded())->toHaveCount(1);
});

it('runs no tool of a provider step whose id repeats one earlier in the conversation (Anthropic)', function (): void {
    Http::fake(['*' => Http::sequence()->push(preflightAnthropicToolUse('toolu_0'))->push(preflightAnthropicToolUse('toolu_0'))->push(preflightAnthropicText())]);
    Http::preventStrayRequests();
    $ran = 0;
    $code = null;

    try {
        Prism::text()->using('anthropic', 'm')->withTools([preflightTool($ran, false)])->withMaxSteps(4)->withPrompt('go')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    // The first step's tool runs; the second step reuses its id and runs nothing.
    expect($code)->toBe('duplicate_tool_call_id')
        ->and($ran)->toBe(1)
        ->and(Http::recorded())->toHaveCount(2);
});

it('runs no tool of a provider step whose call_id repeats one earlier in the conversation (OpenAI Responses)', function (): void {
    $call = fn (): array => [
        'id' => 'resp_t', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
        'output' => [['id' => 'fc_'.uniqid(), 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_0', 'name' => 'gate_x', 'arguments' => '{"token":"a"}']],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
    Http::fake(['*' => Http::sequence()->push($call())->push($call())->push(preflightResponsesText())]);
    Http::preventStrayRequests();
    $ran = 0;
    $code = null;

    try {
        Prism::text()->using('openai', 'm')->withTools([preflightTool($ran, false)])->withMaxSteps(4)->withPrompt('go')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('duplicate_tool_call_id')
        ->and($ran)->toBe(1)
        ->and(Http::recorded())->toHaveCount(2);
});
