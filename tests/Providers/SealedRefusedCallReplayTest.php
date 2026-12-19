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
| A refused call, stored sealed, replays
|--------------------------------------------------------------------------
|
| A harness stores a call it refused with its arguments sealed as the text
| "]", in the call and in the stored provider record alike, and answers it
| with a "not run" result stating no arguments. The stored record is the
| call's own, so it ties: the call is sent once, with empty arguments, and
| the result pairs with it. A later call reusing the id is renamed.
|
*/

/** @return list<string> the tool calls and results the request carried, in wire order */
function sealedWire(string $provider, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);

    try {
        Prism::text()->using($provider, 'm')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        if ($e->code() !== null) {
            return ['refused: '.$e->code()];
        }
    }

    expect(Http::recorded())->toHaveCount(1);
    $body = json_decode((string) Http::recorded()[0][0]->body(), true);

    if ($provider === 'openai') {
        return array_values(array_map(
            fn (array $item): string => $item['type'] === 'function_call'
                ? 'call '.($item['id'] ?? '-').'/'.$item['call_id'].' '.$item['arguments']
                : 'result '.$item['call_id'].'='.$item['output'],
            array_filter($body['input'], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)),
        ));
    }

    // Read as objects, so an empty input object stays one.
    $wire = [];
    foreach (json_decode((string) Http::recorded()[0][0]->body(), false)->messages as $message) {
        foreach (is_array($message->content) ? $message->content : [] as $block) {
            if ($block->type === 'tool_use') {
                $wire[] = 'call '.$block->id.' '.json_encode($block->input);
            } elseif ($block->type === 'tool_result') {
                $wire[] = 'result '.$block->tool_use_id.'='.$block->content;
            }
        }
    }

    return $wire;
}

function sealedBlock(string $id, mixed $input): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => 'p', 'input' => $input];
}

function sealedItem(string $id, string $callId, string $arguments): array
{
    return ['type' => 'function_call', 'id' => $id, 'call_id' => $callId, 'name' => 'p', 'arguments' => $arguments, 'status' => 'completed'];
}

it('replays a sealed refused call (Anthropic)', function (string $case): void {
    $messages = match ($case) {
        'lone' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('c1', 'p', ']')], ['content_blocks' => [sealedBlock('c1', ']')]]),
            new ToolResultMessage([new ToolResult('c1', 'p', [], 'not run')]),
            new UserMessage('z'),
        ],
        'next to a good call' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('c1', 'p', ']'), new ToolCall('c2', 'p', ['q' => 'b'])], ['content_blocks' => [sealedBlock('c1', ']'), sealedBlock('c2', ['q' => 'b'])]]),
            new ToolResultMessage([new ToolResult('c1', 'p', [], 'not run'), new ToolResult('c2', 'p', [], 'ok')]),
            new UserMessage('z'),
        ],
        'id reused in a later step' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('c1', 'p', ']')], ['content_blocks' => [sealedBlock('c1', ']')]]),
            new ToolResultMessage([new ToolResult('c1', 'p', [], 'not run')]),
            new AssistantMessage('', [new ToolCall('c1', 'p', ['q' => 'b'])]),
            new ToolResultMessage([new ToolResult('c1', 'p', ['q' => 'b'], 'ok')]),
            new UserMessage('z'),
        ],
    };

    expect(sealedWire('anthropic', $messages))->toBe(match ($case) {
        'lone' => ['call c1 {}', 'result c1=not run'],
        'next to a good call' => ['call c1 {}', 'call c2 {"q":"b"}', 'result c1=not run', 'result c2=ok'],
        'id reused in a later step' => ['call c1 {}', 'result c1=not run', 'call c1_1 {"q":"b"}', 'result c1_1=ok'],
    });
})->with(['lone', 'next to a good call', 'id reused in a later step']);

it('replays a sealed refused call (Responses)', function (string $case): void {
    $messages = match ($case) {
        'lone' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'p', ']', 'call_1')], ['output_items' => [sealedItem('fc_1', 'call_1', ']')]]),
            new ToolResultMessage([new ToolResult('fc_1', 'p', [], 'not run', 'call_1')]),
            new UserMessage('z'),
        ],
        'next to a good call' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'p', ']', 'call_1'), new ToolCall('fc_2', 'p', ['q' => 'b'], 'call_2')], ['output_items' => [sealedItem('fc_1', 'call_1', ']'), sealedItem('fc_2', 'call_2', '{"q":"b"}')]]),
            new ToolResultMessage([new ToolResult('fc_1', 'p', [], 'not run', 'call_1'), new ToolResult('fc_2', 'p', [], 'ok', 'call_2')]),
            new UserMessage('z'),
        ],
        'call_id reused in a later step' => [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'p', ']', 'call_1')], ['output_items' => [sealedItem('fc_1', 'call_1', ']')]]),
            new ToolResultMessage([new ToolResult('fc_1', 'p', [], 'not run', 'call_1')]),
            new AssistantMessage('', [new ToolCall('fc_2', 'p', ['q' => 'b'], 'call_1')]),
            new ToolResultMessage([new ToolResult('fc_2', 'p', ['q' => 'b'], 'ok', 'call_1')]),
            new UserMessage('z'),
        ],
    };

    expect(sealedWire('openai', $messages))->toBe(match ($case) {
        'lone' => ['call fc_1/call_1 {}', 'result call_1=not run'],
        'next to a good call' => ['call fc_1/call_1 {}', 'call fc_2/call_2 {"q":"b"}', 'result call_1=not run', 'result call_2=ok'],
        'call_id reused in a later step' => ['call fc_1/call_1 {}', 'result call_1=not run', 'call fc_2/call_1_1 {"q":"b"}', 'result call_1_1=ok'],
    });
})->with(['lone', 'next to a good call', 'call_id reused in a later step']);
