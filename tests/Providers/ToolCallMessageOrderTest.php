<?php

declare(strict_types=1);

namespace Tests\Providers;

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
| Calls that share an id are named and answered in message order
|--------------------------------------------------------------------------
|
| Where the wire order of a message's calls differs from the order of its
| tool calls (Responses groups calls by reasoning item; stored Anthropic
| blocks keep the reply's order), the first tool call in message order
| keeps the id, and the k-th result naming an id answers the k-th call
| with it. Items and blocks stay where they are. A result whose name or
| arguments differ from the call it answers is refused. Judged on the
| bytes sent, through Prism::text().
|
*/

/** @return array{0: ?array<string, mixed>, 1: ?PrismException} */
function cmoSend(string $provider, array $messages): array
{
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake([
        'api.openai.com/*' => Http::response([
            'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-5',
            'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'ok']]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
        ]),
        'api.anthropic.com/*' => Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]),
    ]);

    $error = null;

    try {
        Prism::text()->using($provider, $provider === 'openai' ? 'gpt-5' : 'claude-opus-5-5')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true), $error];
}

function cmoCall(string $id, string $q, string $resultId, string $reasoningId): ToolCall
{
    return new ToolCall($id, 'probe', ['q' => $q], $resultId, $reasoningId, []);
}

/** @return list<ToolResult> */
function cmoResults(array $rows): array
{
    return array_map(fn (array $row): ToolResult => new ToolResult($row[0], 'probe', ['q' => $row[1]], 'ok '.$row[1], $row[2]), $rows);
}

it('names and answers Responses calls in message order when reasoning groups them apart', function (string $pId, string $qId, array $expected): void {
    [$body, $error] = cmoSend('openai', [
        new UserMessage('go'),
        new AssistantMessage('', [cmoCall('fc_z', 'z', 'call_z', 'rs_2'), cmoCall($pId, 'p', 'call_x', 'rs_1'), cmoCall($qId, 'q', 'call_x', 'rs_2')]),
        new ToolResultMessage(cmoResults([['fc_z', 'z', 'call_z'], [$pId, 'p', 'call_x'], [$qId, 'q', 'call_x']])),
    ]);

    expect($error)->toBeNull()
        ->and(json_encode(array_slice($body['input'], 1)))->toBe(json_encode($expected));
})->with([
    'distinct item ids' => ['fc_p', 'fc_q', [
        ['type' => 'reasoning', 'id' => 'rs_2', 'summary' => []],
        ['id' => 'fc_z', 'call_id' => 'call_z', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"z"}'],
        ['id' => 'fc_q', 'call_id' => 'call_x_1', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"q"}'],
        ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
        ['id' => 'fc_p', 'call_id' => 'call_x', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"p"}'],
        ['type' => 'function_call_output', 'call_id' => 'call_z', 'output' => 'ok z'],
        ['type' => 'function_call_output', 'call_id' => 'call_x', 'output' => 'ok p'],
        ['type' => 'function_call_output', 'call_id' => 'call_x_1', 'output' => 'ok q'],
    ]],
    'same item ids' => ['fc_x', 'fc_x', [
        ['type' => 'reasoning', 'id' => 'rs_2', 'summary' => []],
        ['id' => 'fc_z', 'call_id' => 'call_z', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"z"}'],
        ['id' => 'fc_x_1', 'call_id' => 'call_x_1', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"q"}'],
        ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
        ['id' => 'fc_x', 'call_id' => 'call_x', 'type' => 'function_call', 'name' => 'probe', 'arguments' => '{"q":"p"}'],
        ['type' => 'function_call_output', 'call_id' => 'call_z', 'output' => 'ok z'],
        ['type' => 'function_call_output', 'call_id' => 'call_x', 'output' => 'ok p'],
        ['type' => 'function_call_output', 'call_id' => 'call_x_1', 'output' => 'ok q'],
    ]],
]);

it('names and answers stored Anthropic blocks by the tool calls they record', function (): void {
    [$body, $error] = cmoSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_t', 'probe', ['q' => 'p']), new ToolCall('toolu_t', 'probe', ['q' => 'q'])], ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'toolu_t', 'name' => 'probe', 'input' => ['q' => 'q']],
            ['type' => 'tool_use', 'id' => 'toolu_t', 'name' => 'probe', 'input' => ['q' => 'p']],
        ]]),
        new ToolResultMessage(cmoResults([['toolu_t', 'p', null], ['toolu_t', 'q', null]])),
    ]);

    expect($error)->toBeNull()
        ->and(json_encode(array_slice($body['messages'], 1)))->toBe(json_encode([
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_t_1', 'name' => 'probe', 'input' => ['q' => 'q']],
                ['type' => 'tool_use', 'id' => 'toolu_t', 'name' => 'probe', 'input' => ['q' => 'p']],
            ]],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_t', 'content' => 'ok p'],
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_t_1', 'content' => 'ok q'],
            ]],
        ]));
});

it('refuses same-id results whose arguments differ from the calls they answer in order', function (string $provider): void {
    $calls = $provider === 'openai'
        ? [cmoCall('fc_x', 'p', 'call_x', 'rs_1'), cmoCall('fc_x', 'q', 'call_x', 'rs_1')]
        : [new ToolCall('toolu_t', 'probe', ['q' => 'p']), new ToolCall('toolu_t', 'probe', ['q' => 'q'])];
    $id = $provider === 'openai' ? 'fc_x' : 'toolu_t';
    $resultId = $provider === 'openai' ? 'call_x' : null;

    [$body, $error] = cmoSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', $calls),
        new ToolResultMessage(cmoResults([[$id, 'q', $resultId], [$id, 'p', $resultId]])),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
})->with(['openai', 'anthropic']);

it('puts same-id results in call order by their tool names', function (): void {
    [$body, $error] = cmoSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_t', 'probe', ['q' => 'p']), new ToolCall('toolu_t', 'other', ['q' => 'q'])]),
        new ToolResultMessage([new ToolResult('toolu_t', 'other', [], 'ok q'), new ToolResult('toolu_t', 'probe', [], 'ok p')]),
    ]);

    expect($error)->toBeNull()
        ->and($body['messages'][2]['content'])->toBe([
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_t', 'content' => 'ok p'],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_t_1', 'content' => 'ok q'],
        ]);
});

it('refuses a same-id result whose tool name differs from the call it answers in order', function (): void {
    [$body, $error] = cmoSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_t', 'probe', ['q' => 'p']), new ToolCall('toolu_t', 'probe', ['q' => 'q'])]),
        new ToolResultMessage([new ToolResult('toolu_t', 'probe', [], 'ok p'), new ToolResult('toolu_t', 'other', [], 'ok q')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
});

it('sends same-id results in order when they carry no arguments and name their calls', function (): void {
    [$body, $error] = cmoSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('toolu_t', 'probe', ['q' => 'p']), new ToolCall('toolu_t', 'probe', ['q' => 'q'])]),
        new ToolResultMessage([new ToolResult('toolu_t', 'probe', [], 'ok p'), new ToolResult('toolu_t', 'probe', [], 'ok q')]),
    ]);

    expect($error)->toBeNull()
        ->and(array_column($body['messages'][2]['content'], 'tool_use_id'))->toBe(['toolu_t', 'toolu_t_1']);
});

it('fills each same-id, same-name group of calls with its results in row order', function (string $provider): void {
    [$body, $error] = cmoSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_b', 'free', ['q' => 'a']), new ToolCall('call_b', 'echo', ['q' => 'b']), new ToolCall('call_b', 'free', ['q' => 'c'])]),
        new ToolResultMessage([new ToolResult('call_b', 'free', [], 'ran a'), new ToolResult('call_b', 'free', [], 'ran c'), new ToolResult('call_b', 'echo', [], 'denied b')]),
    ]);

    expect($error)->toBeNull();

    $sent = $provider === 'anthropic'
        ? array_column($body['messages'][2]['content'], 'content')
        : array_column(array_values(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output')), 'output');

    expect($sent)->toBe(['ran a', 'denied b', 'ran c']);
})->with(['anthropic', 'openai']);

it('refuses same-id, same-name results whose row order contradicts their calls arguments', function (string $provider): void {
    [$body, $error] = cmoSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_x', 'echo', ['r' => '1']), new ToolCall('call_x', 'echo', ['r' => '9'])]),
        new ToolResultMessage([new ToolResult('call_x', 'echo', ['r' => '9'], 'nine'), new ToolResult('call_x', 'echo', ['r' => '1'], 'one')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
})->with(['anthropic', 'openai']);

it('keeps the row order of a step when a same-id, same-name group has more results than calls', function (string $provider): void {
    [$body, $error] = cmoSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_b', 'free', ['q' => 'a']), new ToolCall('call_b', 'echo', ['q' => 'b'])]),
        new ToolResultMessage([new ToolResult('call_b', 'free', [], 'ran a'), new ToolResult('call_b', 'free', [], 'ran again')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
})->with(['anthropic', 'openai']);
