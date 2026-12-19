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
| An empty tool input is sent as a JSON object
|--------------------------------------------------------------------------
|
| Anthropic requires a tool_use input to be an object and Responses requires
| function_call arguments to be the text of one. Read from the request bytes
| as sent, where an empty object and an empty list differ.
|
*/

function emptyInputBody(string $provider, array $calls, ?array $stored): string
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);
    $openai = $provider === 'openai';

    $results = array_map(fn (ToolCall $call): ToolResult => new ToolResult($call->id, $call->name, [], 'done', $call->resultId), $calls);

    try {
        Prism::text()->using($provider, 'm')->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', $calls, $stored === null ? [] : [$openai ? 'output_items' : 'content_blocks' => $stored]),
            new ToolResultMessage($results),
            new UserMessage('next'),
        ])->asText();
    } catch (PrismException $e) {
        if ($e->code() !== null) {
            return 'refused '.$e->code();
        }
    }

    return (string) Http::recorded()[0][0]->body();
}

it('sends an empty tool input as a JSON object (Anthropic)', function (array $calls, ?array $stored): void {
    $body = emptyInputBody('anthropic', $calls, $stored);

    expect($body)->toContain('"input":{}')
        ->and($body)->not->toContain('"input":[]');
})->with([
    'a call with no arguments' => [[new ToolCall('a', 'f', [])], null],
    'a call with no arguments, beside stored content' => [[new ToolCall('a', 'f', [])], [['type' => 'text', 'text' => 'looking']]],
    'a call with unusable arguments, sent empty' => [[new ToolCall('a', 'f', '{bad')], [['type' => 'text', 'text' => 'looking']]],
    'a call held by its identical stored record' => [[new ToolCall('a', 'f', '{bad')], [['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => '{bad']]],
    'a stored record of a call with no arguments' => [[new ToolCall('a', 'f', [])], [['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => []]]],
]);

it('sends empty function_call arguments as the text of a JSON object (Responses)', function (array $calls, ?array $stored): void {
    $body = emptyInputBody('openai', $calls, $stored);

    expect($body)->toContain('"arguments":"{}"')
        ->and($body)->not->toContain('"arguments":"[]"');
})->with([
    'a call with no arguments' => [[new ToolCall('a', 'f', [], 'call_a')], null],
    'a call with no arguments, beside stored content' => [[new ToolCall('a', 'f', [], 'call_a')], [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'looking', 'annotations' => []]]]]],
    'a call with unusable arguments, sent empty' => [[new ToolCall('a', 'f', '{bad', 'call_a')], [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'looking', 'annotations' => []]]]]],
    'a call held by its identical stored record' => [[new ToolCall('a', 'f', '{bad', 'call_a')], [['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{bad']]],
    'a stored record of a call with no arguments' => [[new ToolCall('a', 'f', [], 'call_a')], [['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '[]']]],
]);
