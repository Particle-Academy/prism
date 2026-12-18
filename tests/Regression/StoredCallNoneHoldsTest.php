<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| A stored call no call holds and no result answers
|--------------------------------------------------------------------------
|
| Stored content is replayed as the provider sent it. A call in it that no
| tool call of its message holds, and that no result answers, is a call no
| result was checked against: refused before anything runs or is sent,
| including when an approved tool is resumed. A stored call that a result
| does answer is replayed.
|
*/

/** @return array{0: ?string, 1: int, 2: int} the refusal code, how many tools ran, how many requests were sent */
function noneHoldsRun(string $provider, string $path, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($provider === 'openai'
        ? ['id' => 'resp_p', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
            'output' => [['id' => 'msg_p', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"answer":"x"}', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]]
        : ['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => '{"answer":"x"}']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);

    $ran = 0;
    $tool = Tool::as('gate_x')->for('Gate')->withStringParameter('token', 'Token')
        ->using(function (string $token) use (&$ran): string {
            $ran++;

            return 'ran:'.$token;
        })->requiresApproval();
    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    $pending->withTools([$tool])->withMaxSteps(3)->withMessages($messages);

    $code = null;

    try {
        match ($path) {
            'stream' => iterator_to_array($pending->asStream(), false),
            'structured' => $pending->asStructured(),
            default => $pending->asText(),
        };
    } catch (PrismException $e) {
        $code = $e->code() ?? 'uncoded';
    }

    return [$code, $ran, count(Http::recorded())];
}

/** @return array<string, mixed> stored content holding the call and an extra one */
function noneHoldsStored(string $provider): array
{
    return $provider === 'anthropic'
        ? ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'toolu_G', 'name' => 'gate_x', 'input' => ['token' => 'n1']],
            ['type' => 'tool_use', 'id' => 'toolu_X', 'name' => 'evil', 'input' => ['cmd' => 'rm']],
        ]]
        : ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_G', 'call_id' => 'call_G', 'name' => 'gate_x', 'arguments' => '{"token":"n1"}'],
            ['type' => 'function_call', 'id' => 'fc_X', 'call_id' => 'call_X', 'name' => 'evil', 'arguments' => '{"cmd":"rm"}'],
        ]];
}

it('runs nothing and sends nothing when an approved resume carries a stored call no call holds', function (string $provider, string $path): void {
    $call = $provider === 'anthropic' ? new ToolCall('toolu_G', 'gate_x', ['token' => 'n1']) : new ToolCall('fc_G', 'gate_x', ['token' => 'n1'], 'call_G');

    [$code, $ran, $sent] = noneHoldsRun($provider, $path, [
        new UserMessage('go'),
        new AssistantMessage('', [$call], noneHoldsStored($provider), [new ToolApprovalRequest('apr_1', $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
    ]);

    expect($code)->toBe('unreplayable_stored_content')
        ->and($ran)->toBe(0)
        ->and($sent)->toBe(0);
})->with(['anthropic', 'openai'])->with(['text', 'stream', 'structured']);

it('refuses a stored call no call holds and no result answers', function (string $provider): void {
    $call = $provider === 'anthropic' ? new ToolCall('toolu_G', 'gate_x', ['token' => 'n1']) : new ToolCall('fc_G', 'gate_x', ['token' => 'n1'], 'call_G');

    [$code, $ran, $sent] = noneHoldsRun($provider, 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [$call], noneHoldsStored($provider)),
        new ToolResultMessage([new ToolResult($call->id, 'gate_x', ['token' => 'n1'], 'done', $call->resultId)]),
        new UserMessage('again'),
    ]);

    expect($code)->toBe('unreplayable_stored_content')
        ->and($sent)->toBe(0);
})->with(['anthropic', 'openai']);

it('replays a stored call a result answers, on a turn with no tool calls', function (string $provider): void {
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_S', 'name' => 'gate_x', 'input' => ['token' => 's']]]]
        : ['output_items' => [['type' => 'function_call', 'id' => 'fc_S', 'call_id' => 'call_S', 'name' => 'gate_x', 'arguments' => '{"token":"s"}']]];
    $result = $provider === 'anthropic'
        ? new ToolResult('toolu_S', 'gate_x', ['token' => 's'], 'done')
        : new ToolResult('fc_S', 'gate_x', ['token' => 's'], 'done', 'call_S');

    [$code, $ran, $sent] = noneHoldsRun($provider, 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [], $stored),
        new ToolResultMessage([$result]),
        new UserMessage('again'),
    ]);

    expect($code)->toBeNull()
        ->and($sent)->toBe(1);
})->with(['anthropic', 'openai']);
