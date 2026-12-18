<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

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
| A result pairs only with a call of its own kind
|--------------------------------------------------------------------------
|
| A stored turn can hold a client call (`tool_use`) and a server call
| (`server_tool_use`) under one id. A `tool_result` answers only a
| `tool_use`, and a server tool's result (`*_tool_result`) only a server
| or MCP call, whatever order the blocks were stored in. A result with no
| call of its kind to answer, or whose tool name is another call's, is
| refused before anything is sent.
|
*/

/** @return array{0: ?array<string, mixed>, 1: ?PrismException} */
function sameIdSend(array $messages): array
{
    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::response([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);

    $error = null;

    try {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true), $error];
}

/** @return list<array<string, mixed>> */
function sameIdBlocks(string $order): array
{
    $client = ['type' => 'tool_use', 'id' => 'x', 'name' => 'a', 'input' => ['q' => 'p']];
    $server = ['type' => 'server_tool_use', 'id' => 'x', 'name' => 'web_search', 'input' => ['query' => 'q']];
    $result = ['type' => 'web_search_tool_result', 'tool_use_id' => 'x', 'content' => []];

    return match ($order) {
        'client first' => [$client, $server, $result],
        'server first' => [$server, $result, $client],
        'server, client, result' => [$server, $client, $result],
    };
}

/** @return array<string, string> each call block's sent id, by kind, and each result's sent tool_use_id, by kind */
function sameIdSent(array $body): array
{
    $sent = [];

    foreach ($body['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            match ($block['type']) {
                'tool_use' => $sent['client call'] = $block['id'],
                'server_tool_use' => $sent['server call'] = $block['id'],
                'web_search_tool_result' => $sent['server result'] = $block['tool_use_id'],
                'tool_result' => $sent['client result'] = $block['tool_use_id'],
                default => null,
            };
        }
    }

    return $sent;
}

it('pairs each result with the call of its own kind that shares its id', function (string $order, string $name): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('x', 'a', ['q' => 'p'])], ['content_blocks' => sameIdBlocks($order)]),
        new ToolResultMessage([new ToolResult('x', $name, [], 'client output')]),
    ]);

    expect($error)->toBeNull();

    $sent = sameIdSent($body);

    expect($sent['client result'])->toBe($sent['client call'])
        ->and($sent['server result'])->toBe($sent['server call'])
        ->and($sent['client call'])->not->toBe($sent['server call']);
})->with(['client first', 'server first', 'server, client, result'])->with([
    'unnamed' => [''],
    'named for its call' => ['a'],
]);

it('refuses a result named for the server call that shares its id', function (string $order): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('x', 'a', ['q' => 'p'])], ['content_blocks' => sameIdBlocks($order)]),
        new ToolResultMessage([new ToolResult('x', 'web_search', [], 'client output')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
})->with(['client first', 'server first']);

it('refuses a server result with no server call of its id to answer', function (): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('x', 'a', ['q' => 'p'])], ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'x', 'name' => 'a', 'input' => ['q' => 'p']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'x', 'content' => []],
        ]]),
        new ToolResultMessage([new ToolResult('x', 'a', [], 'client output')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
});

it('refuses a client result with only a server call of its id to answer', function (): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [], ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'x', 'name' => 'web_search', 'input' => ['query' => 'q']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'x', 'content' => []],
        ]]),
        new ToolResultMessage([new ToolResult('x', 'a', [], 'client output')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
});

it('pairs each result with its own kind when the server call is stored as a provider tool call', function (string $name): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('x', 'a', ['q' => 'p'])], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'x', 'name' => 'web_search', 'input' => '{"query":"q"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'x', 'content' => []]],
        ]),
        new ToolResultMessage([new ToolResult('x', $name, [], 'client output')]),
    ]);

    expect($error)->toBeNull();

    $sent = sameIdSent($body);

    expect($sent['client result'])->toBe($sent['client call'])
        ->and($sent['server result'])->toBe($sent['server call'])
        ->and($sent['client call'])->not->toBe($sent['server call']);
})->with([
    'unnamed' => [''],
    'named for its call' => ['a'],
]);

it('refuses a result named for a server call stored as a provider tool call under its id', function (): void {
    [$body, $error] = sameIdSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('x', 'a', ['q' => 'p'])], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'x', 'name' => 'web_search', 'input' => '{"query":"q"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'x', 'content' => []]],
        ]),
        new ToolResultMessage([new ToolResult('x', 'web_search', [], 'client output')]),
    ]);

    expect($body)->toBeNull()
        ->and($error?->errorCode())->toBe('duplicate_tool_call_id');
});
