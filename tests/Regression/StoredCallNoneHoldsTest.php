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
function noneHoldsRun(string $provider, string $path, array $messages, bool $tools = true, bool $approval = true): array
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
        });
    if ($approval) {
        $tool->requiresApproval();
    }
    $pending = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'Answer', [new StringSchema('answer', 'Answer')], ['answer']))
        : Prism::text()->using($provider, 'm');
    if ($tools) {
        $pending->withTools([$tool]);
    }

    $pending->withMaxSteps(3)->withMessages($messages);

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
            ['type' => 'tool_use', 'id' => 'toolu_X', 'name' => 'other', 'input' => ['q' => 'z']],
        ]]
        : ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_G', 'call_id' => 'call_G', 'name' => 'gate_x', 'arguments' => '{"token":"n1"}'],
            ['type' => 'function_call', 'id' => 'fc_X', 'call_id' => 'call_X', 'name' => 'other', 'arguments' => '{"q":"z"}'],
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

it('refuses a stored call a result answers, on a turn with no tool calls, sending nothing', function (string $provider): void {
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

    expect($code)->toBe('unreplayable_stored_content')
        ->and($sent)->toBe(0);
})->with(['anthropic', 'openai']);

/** A turn whose call is held by its stored record and answered. */
function noneHoldsTurn(string $provider, string $id, array $extra = []): array
{
    $call = $provider === 'anthropic' ? new ToolCall($id, 'gate_x', ['token' => $id]) : new ToolCall('fc_'.$id, 'gate_x', ['token' => $id], 'call_'.$id);
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [['type' => 'tool_use', 'id' => $id, 'name' => 'gate_x', 'input' => ['token' => $id]], ...$extra]]
        : ['output_items' => [['type' => 'function_call', 'id' => 'fc_'.$id, 'call_id' => 'call_'.$id, 'name' => 'gate_x', 'arguments' => json_encode(['token' => $id])], ...$extra]];

    return [
        new AssistantMessage('', [$call], $stored),
        new ToolResultMessage([new ToolResult($call->id, 'gate_x', ['token' => $id], 'done', $call->resultId)]),
        new UserMessage('next'),
    ];
}

function noneHoldsOther(string $provider): array
{
    return $provider === 'anthropic'
        ? ['type' => 'tool_use', 'id' => 'toolu_X', 'name' => 'other', 'input' => ['q' => 'z']]
        : ['type' => 'function_call', 'id' => 'fc_X', 'call_id' => 'call_X', 'name' => 'other', 'arguments' => '{"q":"z"}'];
}

it('refuses a stored call no call holds and no result answers in any turn', function (string $provider, string $turn): void {
    $turns = [
        noneHoldsTurn($provider, 't1', $turn === 'earlier' ? [noneHoldsOther($provider)] : []),
        noneHoldsTurn($provider, 't2', $turn === 'middle' ? [noneHoldsOther($provider)] : []),
        noneHoldsTurn($provider, 't3', $turn === 'later' ? [noneHoldsOther($provider)] : []),
    ];

    [$code, , $sent] = noneHoldsRun($provider, 'text', [new UserMessage('go'), ...array_merge(...$turns)]);

    expect([$code, $sent])->toBe(['unreplayable_stored_content', 0]);
})->with(['anthropic', 'openai'])->with(['earlier', 'middle', 'later']);

// A stored block under a call's id with other arguments holds no call; the
// call it shares an id with is still awaiting its result.
it('refuses a stored call under another tool sharing a pending call\'s id (Anthropic)', function (bool $tools, string $expected): void {
    [$code, $ran, $sent] = noneHoldsRun('anthropic', 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_G', 'gate_x', ['token' => 'n1'])], ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'toolu_G', 'name' => 'other', 'input' => ['q' => 'z']],
        ]]),
        new UserMessage('next'),
    ], $tools);

    expect([$code, $ran, $sent])->toBe([$expected, 0, 0]);
})->with([
    // Nothing answers the stored call.
    'replayed as it is' => [false, 'unreplayable_stored_content'],
    // Judged as handed in, before the run adds a result for the call: the
    // stored call is still one nothing the caller gave answers.
    'with the call\'s tool to run' => [true, 'unreplayable_stored_content'],
]);

// A stored item that shares only the item id of an answered call, under a
// call_id of its own, holds no call and nothing answers it.
it('refuses a stored item sharing only an answered call\'s item id (Responses)', function (): void {
    [$code, , $sent] = noneHoldsRun('openai', 'text', [
        new UserMessage('go'),
        ...noneHoldsTurn('openai', 't1', [['type' => 'function_call', 'id' => 'fc_t1', 'call_id' => 'call_X', 'name' => 'other', 'arguments' => '{"q":"z"}']]),
    ]);

    expect([$code, $sent])->toBe(['unreplayable_stored_content', 0]);
});

it('refuses a stored call naming another tool that its call holds by id and arguments when nothing answers it', function (string $provider, string $path): void {
    $messages = $provider === 'anthropic'
        ? [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('toolu_g', 'gate_x', ['token' => 'n1'])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_g', 'name' => 'other', 'input' => ['token' => 'n1']],
            ]]),
            new UserMessage('next'),
        ]
        : [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_g', 'gate_x', ['token' => 'n1'], 'call_g')], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_g', 'call_id' => 'call_g', 'name' => 'other', 'arguments' => '{"token":"n1"}'],
            ]]),
            new UserMessage('next'),
        ];

    expect(noneHoldsRun($provider, $path, $messages, false))->toBe(['unreplayable_stored_content', 0, 0]);
})->with(['anthropic', 'openai'])->with(['text', 'stream', 'structured']);

it('refuses a stored call naming another tool beside its pending call at the end of the request', function (string $provider, string $path, bool $tools): void {
    $messages = $provider === 'anthropic'
        ? [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('toolu_g', 'gate_x', ['token' => 'n1'])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_g', 'name' => 'other', 'input' => ['token' => 'n1']],
            ]]),
        ]
        : [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_g', 'gate_x', ['token' => 'n1'], 'call_g')], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_g', 'call_id' => 'call_g', 'name' => 'other', 'arguments' => '{"token":"n1"}'],
            ]]),
        ];

    // The call's tool runs nothing first: the request is refused before it.
    expect(noneHoldsRun($provider, $path, $messages, $tools, false))->toBe(['unreplayable_stored_content', 0, 0]);
})->with(['anthropic', 'openai'])->with(['text', 'stream', 'structured'])->with(['no tools' => false, 'the call\'s tool' => true]);

it('refuses a stored call naming another tool beside its gated pending call, whatever the decision', function (string $provider, string $path, string $decision): void {
    $call = $provider === 'anthropic' ? new ToolCall('toolu_g', 'gate_x', ['token' => 'n1']) : new ToolCall('fc_g', 'gate_x', ['token' => 'n1'], 'call_g');
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_g', 'name' => 'other', 'input' => ['token' => 'n1']]]]
        : ['output_items' => [['type' => 'function_call', 'id' => 'fc_g', 'call_id' => 'call_g', 'name' => 'other', 'arguments' => '{"token":"n1"}']]];
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [$call], $stored, [new ToolApprovalRequest('apr_1', $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
    ];

    if ($decision !== 'none') {
        $messages[] = new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $decision === 'approved')]);
    }

    // A result the run makes up answers nothing the caller's conversation
    // stored: judged as handed in, before any call is resolved.
    expect(noneHoldsRun($provider, $path, $messages))->toBe(['unreplayable_stored_content', 0, 0]);
})->with(['anthropic', 'openai'])->with(['text', 'stream', 'structured'])->with(['no decision' => 'none', 'approved' => 'approved', 'denied' => 'denied']);
