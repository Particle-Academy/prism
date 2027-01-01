<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

/*
 * A reply can end as `tool_calls` and hold no call. There is nothing to run,
 * and the same request again would only bring the same reply, so the run ends.
 */

/** One reply of the Chat Completions format, or of Qwen, whole or streamed. */
function noCallReply(string $provider, bool $stream, array $message, string $finish): string
{
    $usage = ['prompt_tokens' => 2, 'completion_tokens' => 3, 'total_tokens' => 5];
    $reply = fn (array $choice, bool $last = true): string => json_encode($provider === 'qwen'
        ? ['output' => ['choices' => [$choice]], ...($last ? ['usage' => ['input_tokens' => 2, 'output_tokens' => 3]] : []), 'request_id' => 'r']
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], ...($last ? ['usage' => $usage] : [])]);

    if (! $stream) {
        return $reply(['message' => $message, 'finish_reason' => $finish]);
    }

    $holds = $provider === 'qwen' ? 'message' : 'delta';

    return 'data: '.$reply([$holds => $message, 'finish_reason' => $provider === 'qwen' ? 'null' : null], false)."\n\n"
        .'data: '.$reply([$holds => ['role' => 'assistant', 'content' => ''], 'finish_reason' => $finish])."\n\n"
        .($provider === 'qwen' ? '' : "data: [DONE]\n\n");
}

/**
 * @param  list<array{0: array<string, mixed>, 1: string}>  $replies  the last one is repeated
 * @return array{sent: int, ran: int, text: string, end: FinishReason, steps: list<FinishReason|null>, completion: int}
 */
function noCallRun(string $provider, string $mode, array $replies, int $maxSteps): array
{
    foreach (['openai', 'deepseek', 'groq', 'mistral', 'openrouter', 'qwen', 'requesty', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    $sent = 0;
    $ran = 0;
    Http::swap(new Factory);
    Http::fake(function () use (&$sent, $replies, $provider, $mode) {
        $reply = $replies[$sent] ?? end($replies);
        $sent++;

        return Http::response(noCallReply($provider, $mode === 'stream', ...$reply), 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $request = Prism::text()->using($provider, 'm')->withPrompt('GO')->withMaxSteps($maxSteps)->withTools([Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return "PAID {$to}";
    })]);

    try {
        if ($mode === 'text') {
            $response = $request->asText();

            return ['sent' => $sent, 'ran' => $ran, 'text' => $response->text, 'end' => $response->finishReason, 'steps' => $response->steps->pluck('finishReason')->all(), 'completion' => $response->usage->completionTokens];
        }

        $events = collect(iterator_to_array($request->asStream(), false));
    } finally {
        expect($sent)->toBe(count($replies));
    }

    $end = $events->whereInstanceOf(StreamEndEvent::class)->sole();

    return ['sent' => $sent, 'ran' => $ran, 'text' => $events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''), 'end' => $end->finishReason, 'steps' => $events->whereInstanceOf(StepFinishEvent::class)->pluck('finishReason')->all(), 'completion' => $end->usage->completionTokens];
}

dataset('providers that end as tool_calls', function (): Generator {
    foreach (['openai', 'azure', 'deepseek', 'groq', 'mistral', 'openrouter', 'qwen', 'requesty', 'xai', 'z'] as $provider) {
        foreach (in_array($provider, ['xai', 'z'], true) ? ['stream'] : ['text', 'stream'] as $mode) {
            yield "{$provider}, {$mode}" => [$provider, $mode];
        }
    }
});

it('ends after one request when a reply ends with tool calls and holds none', function (string $provider, string $mode, array $calls, int $maxSteps): void {
    $run = noCallRun($provider, $mode, [[['role' => 'assistant', 'content' => 'Hello', ...$calls], 'tool_calls']], $maxSteps);

    expect([$run['sent'], $run['ran'], $run['text'], $run['end'], $run['completion']])->toBe([1, 0, 'Hello', FinishReason::ToolCalls, 3]);

    // An Azure stream has no step events, and the steps of these others name no reason.
    if (! in_array([$provider, $mode], [['azure', 'stream'], ['openai', 'stream'], ['qwen', 'stream'], ['requesty', 'stream']], true)) {
        expect($run['steps'])->toBe([FinishReason::ToolCalls]);
    }
})->with('providers that end as tool_calls')
    ->with(['no field' => [[]], 'null' => [['tool_calls' => null]], 'an empty list' => [['tool_calls' => []]]])
    ->with(['one step' => [1], 'three steps' => [3]]);

it('ends the same way after a step that ran a tool', function (string $provider, string $mode): void {
    $call = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]];
    $run = noCallRun($provider, $mode, [[$call, 'tool_calls'], [['role' => 'assistant', 'content' => 'Hello'], 'tool_calls']], 5);

    expect([$run['sent'], $run['ran'], $run['text'], $run['end']])->toBe([2, 1, 'Hello', FinishReason::ToolCalls]);
})->with('providers that end as tool_calls');

it('throws when the calls of such a reply cannot be read', function (string $provider, string $mode, array $calls): void {
    expect(fn (): array => noCallRun($provider, $mode, [[['role' => 'assistant', 'content' => 'Hello', ...$calls], 'tool_calls']], 3))
        ->toThrow(PrismException::class);
})->with('providers that end as tool_calls')->with([
    'a text' => [['tool_calls' => 'pay']],
    'a list of nothing' => [['tool_calls' => [null]]],
    'a list of an empty call' => [['tool_calls' => [[]]]],
    'the older field' => [['function_call' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]],
]);

it('still throws for a text of xAI and Z', function (string $provider, string $message): void {
    expect(fn (): array => noCallRun($provider, 'text', [[['role' => 'assistant', 'content' => 'Hello'], 'tool_calls']], 3))
        ->toThrow(PrismException::class, $message);
})->with([['xai', 'XAI: finish reason is tool_calls but no tool calls found in response'], ['z', 'Z: finish reason is tool_calls but no tool calls found in response']]);

it('does not hold an unread field of an earlier step against the last one', function (string $provider): void {
    $call = ['role' => 'assistant', 'content' => '', 'function_call' => ['name' => 'pay', 'arguments' => '{}'], 'tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]];
    $run = noCallRun($provider, 'stream', [[$call, 'tool_calls'], [['role' => 'assistant', 'content' => 'Hello'], 'tool_calls']], 5);

    expect([$run['sent'], $run['ran'], $run['text'], $run['end']])->toBe([2, 1, 'Hello', FinishReason::ToolCalls]);
})->with(['openai', 'azure', 'deepseek', 'groq', 'mistral', 'openrouter', 'qwen', 'requesty', 'xai', 'z']);
