<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A model step may call a tool under the id of a call an earlier step made
 * and that has its answer. The later call is a call of its own: it runs once,
 * it is sent in the next request beside the earlier call under an id of its
 * own, with its own answer, and neither call is dropped.
 *
 * Driven through Prism::text() and asStream() over faked HTTP, offline.
 */

function laterStepReply(string $provider, int $n, string $arguments): array
{
    if ($provider === 'anthropic') {
        $content = $n === 1 ? [['type' => 'tool_use', 'id' => 'call_a', 'name' => 'lookup', 'input' => json_decode($arguments, true)]] : [['type' => 'text', 'text' => 'Done.']];

        return ['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
            'stop_reason' => $n === 1 ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    if ($provider === 'responses') {
        $output = $n === 1
            ? [['id' => 'fc_a', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_a', 'name' => 'lookup']]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]];

        return ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
    }

    $message = $n === 1
        ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => $arguments]]]]
        : ['role' => 'assistant', 'content' => 'Done.'];

    return ['id' => 'c'.$n, 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $n === 1 ? 'tool_calls' : 'stop']],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

/**
 * The calls a request sends, in order, each with the answer sent for it.
 *
 * @return list<array{0: string, 1: string, 2: mixed}> [wire id, arguments as JSON, answer]
 */
function laterStepCallsSent(array $body): array
{
    $calls = [];
    $answers = [];

    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[] = [$item['call_id'], $item['arguments']];
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $answers[$item['call_id']] = $item['output'];
        }
    }

    foreach ($body['messages'] ?? [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[] = [$call['id'], $call['function']['arguments']];
        }
        if (($message['role'] ?? null) === 'tool') {
            $answers[$message['tool_call_id']] = $message['content'];
        }
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $calls[] = [$block['id'], json_encode($block['input'])];
            } elseif (($block['type'] ?? null) === 'tool_result') {
                $answers[$block['tool_use_id']] = $block['content'];
            }
        }
    }

    return array_map(fn (array $call): array => [$call[0], $call[1], $answers[$call[0]] ?? null], $calls);
}

/**
 * @param  list<string>  $ran
 */
function laterStepTool(array &$ran): \Prism\Prism\Tool
{
    return Tool::as('lookup')->for('Look a key up')->withStringParameter('key', 'Key', false)
        ->using(function (string ...$key) use (&$ran): string {
            $ran[] = $key === [] ? 'none' : implode(',', $key);

            return 'second answer';
        });
}

function laterStepHistory(string $provider, string $arguments): array
{
    $responses = $provider === 'responses';

    return [
        new UserMessage('First question'),
        new AssistantMessage('', [new ToolCall($responses ? 'fc_a' : 'call_a', 'lookup', $arguments, $responses ? 'call_a' : null)]),
        new ToolResultMessage([new ToolResult($responses ? 'fc_a' : 'call_a', 'lookup', json_decode($arguments, true), 'first answer', $responses ? 'call_a' : null)]),
        new UserMessage('Second question'),
    ];
}

beforeEach(function (): void {
    foreach (['anthropic', 'mistral', 'openai'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'not-a-key');
    }
    Http::preventStrayRequests();
});

it('runs a later step\'s call that repeats an answered call\'s id once, and sends both calls, each under its own id with its own answer', function (string $provider): void {
    config()->set('prism.providers.openai.api_format', $provider === 'responses' ? 'responses' : 'chat_completions');
    $arguments = '{"key":"k1"}';
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies, $provider, $arguments) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response(laterStepReply($provider, count($bodies), $arguments));
    });
    $ran = [];

    $response = Prism::text()->using(in_array($provider, ['responses', 'chat'], true) ? 'openai' : $provider, 'm')
        ->withTools([laterStepTool($ran)])->withMaxSteps(5)
        ->withMessages(laterStepHistory($provider, $arguments))->asText();

    $sent = laterStepCallsSent($bodies[1]);

    expect($ran)->toBe(['k1'])
        ->and($bodies)->toHaveCount(2)
        ->and(laterStepCallsSent($bodies[0]))->toBe([['call_a', $arguments, 'first answer']])
        ->and($sent)->toHaveCount(2)
        ->and($sent[0])->toBe(['call_a', $arguments, 'first answer'])
        ->and($sent[1][0])->not->toBe('call_a')
        ->and([$sent[1][1], $sent[1][2]])->toBe([$arguments, 'second answer'])
        ->and(collect($response->messages)->filter(fn ($m): bool => $m instanceof AssistantMessage && $m->toolCalls !== [])->count())->toBe(2);
})->with(['anthropic', 'responses', 'chat', 'mistral']);

it('runs a streamed later step\'s call that repeats an answered call\'s id once, and sends both calls, each under its own id with its own answer', function (): void {
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $bodies = [];
    $line = fn (array $choice): string => 'data: '.json_encode(['id' => 'c1', 'model' => 'm', 'choices' => [$choice]])."\n\n";
    $streams = [
        $line(['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{}']]]], 'finish_reason' => null])
            .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => 'tool_calls'])."data: [DONE]\n\n",
        $line(['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => null])
            .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => 'stop'])."data: [DONE]\n\n",
    ];
    Http::fake(function (Request $request) use (&$bodies, $streams) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response($streams[count($bodies) - 1], 200, ['Content-Type' => 'text/event-stream']);
    });
    $ran = [];

    iterator_to_array(Prism::text()->using('openai', 'm')->withTools([laterStepTool($ran)])->withMaxSteps(5)
        ->withMessages([
            new UserMessage('First question'),
            new AssistantMessage('', [new ToolCall('call_a', 'lookup', '{}')]),
            new ToolResultMessage([new ToolResult('call_a', 'lookup', [], 'first answer')]),
            new UserMessage('Second question'),
        ])->asStream(), false);

    $sent = laterStepCallsSent($bodies[1]);

    expect($ran)->toBe(['none'])
        ->and($bodies)->toHaveCount(2)
        ->and($sent)->toHaveCount(2)
        ->and($sent[0])->toBe(['call_a', '{}', 'first answer'])
        ->and($sent[1][0])->not->toBe('call_a')
        ->and([$sent[1][1], $sent[1][2]])->toBe(['{}', 'second answer']);
});
