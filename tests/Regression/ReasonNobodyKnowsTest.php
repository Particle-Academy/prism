<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;

// A reply that holds a call and ends for a reason Prism does not know is an
// error for every provider, streamed or whole. The call does not run, and the
// app is not shown it. A reason Prism knows says itself why the call did not run.

/** `openai` is Chat Completions here. */
const REASON_CHAT = ['openai', 'groq', 'mistral', 'deepseek', 'xai', 'z', 'openrouter', 'requesty', 'azure'];

/** These name no reason in the exception of a whole reply. */
const REASON_OWN_TEXTS = ['openai' => 'OpenAI: unhandled finish reason', 'azure' => 'Azure: unknown finish reason', 'qwen' => 'Qwen: unknown finish reason'];

const REASON_NAMES = ['openai' => 'OpenAI', 'groq' => 'Groq', 'mistral' => 'Mistral', 'deepseek' => 'DeepSeek', 'xai' => 'XAI', 'z' => 'Z', 'openrouter' => 'OpenRouter', 'requesty' => 'Requesty', 'azure' => 'Azure', 'qwen' => 'Qwen', 'ollama' => 'Ollama', 'anthropic' => 'Anthropic'];

/** Stands for a whole reply without the field of the finish reason. */
const REASON_LEFT_OUT = '~left out~';

/** A reply with this finish reason; `$call` puts a finished call beside its text. */
function reasonReply(string $provider, bool $stream, mixed $reason, bool $call): string
{
    $sse = fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.json_encode($data)."\n\n";
    $text = '{"a":"b"}';
    $calls = $call ? ['tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]] : [];

    if ($provider === 'anthropic') {
        $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        if (! $stream) {
            return (string) json_encode([...$message, 'stop_reason' => $reason, 'content' => [['type' => 'text', 'text' => $text], ...($call ? [['type' => 'tool_use', 'id' => 'call00001', 'name' => 'pay', 'input' => ['to' => 'Bob']]] : [])]]);
        }

        $block = fn (int $index, array $start, array $delta): string => $sse(['type' => 'content_block_start', 'index' => $index, 'content_block' => $start])
            .$sse(['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]).$sse(['type' => 'content_block_stop', 'index' => $index]);

        return $sse(['type' => 'message_start', 'message' => [...$message, 'content' => [], 'stop_reason' => null]])
            .$block(0, ['type' => 'text', 'text' => ''], ['type' => 'text_delta', 'text' => $text])
            .($call ? $block(1, ['type' => 'tool_use', 'id' => 'call00001', 'name' => 'pay', 'input' => (object) []], ['type' => 'input_json_delta', 'partial_json' => '{"to":"Bob"}']) : '')
            .$sse(['type' => 'message_delta', 'delta' => ['stop_reason' => $reason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]])
            .$sse(['type' => 'message_stop']);
    }

    if ($provider === 'ollama') {
        $line = fn (array $message, array $more): string => json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', ...$message], ...$more])."\n";
        $said = ['content' => $text, ...($call ? ['tool_calls' => [['function' => ['name' => 'pay', 'arguments' => ['to' => 'Bob']]]]] : [])];
        $end = ['done' => true, 'done_reason' => $reason, 'prompt_eval_count' => 1, 'eval_count' => 1];

        return $stream ? $line($said, ['done' => false]).$line([], $end) : $line($said, $end);
    }

    $wrap = fn (string $key, array $message, mixed $finish): array => $provider === 'qwen'
        ? ['request_id' => 'r', 'output' => ['choices' => [['message' => $message, 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, $key => $message, 'finish_reason' => $finish]], ...($key === 'message' || $finish !== null ? ['usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]] : [])];

    return $stream
        ? $sse($wrap('delta', ['content' => $text], null)).($call ? $sse($wrap('delta', $calls, null)) : '').$sse($wrap('delta', ['content' => ''], $reason))
        : (string) json_encode($wrap('message', ['role' => 'assistant', 'content' => $text, ...$calls], $reason));
}

/**
 * Asks once, with a tool that counts its calls.
 *
 * @param  'stream'|'text'|'structured'  $way
 * @return array{end: Throwable|FinishReason|null, ran: int, told: int, sent: int}
 */
function reasonAsk(string $provider, string $way, mixed $reason, bool $call = true, bool $approval = false): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    $ran = $told = $sent = 0;
    $end = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$sent, $provider, $way, $reason, $call) {
        $sent++;

        $reply = str_replace(array_map(fn (string $field): string => ",\"{$field}\":\"".REASON_LEFT_OUT.'"', ['finish_reason', 'stop_reason', 'done_reason']), '', reasonReply($provider, $way === 'stream', $reason, $call));

        return Http::response($reply, 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return 'PAID';
    });
    $tools = [$approval ? $tool->requiresApproval() : $tool];

    try {
        if ($way === 'structured') {
            $end = Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->withPrompt('go')->withTools($call ? $tools : [])->withMaxSteps(2)->asStructured()->finishReason;
        } elseif ($way === 'text') {
            $end = Prism::text()->using($provider, 'm')->withPrompt('go')->withTools($tools)->withMaxSteps(2)->asText()->finishReason;
        } else {
            foreach (Prism::text()->using($provider, 'm')->withPrompt('go')->withTools($tools)->withMaxSteps(2)->asStream() as $event) {
                $told += (int) ($event instanceof ToolCallEvent);
                $end = $event instanceof StreamEndEvent ? $event->finishReason : $end;
            }
        }
    } catch (Throwable $error) {
        $end = $error;
    }

    return ['end' => $end, 'ran' => $ran, 'told' => $told, 'sent' => $sent];
}

/** @param  string  $text  what the message says about the end */
function reasonExpectError(array $asked, string $provider, string $way, string $text): void
{
    $error = $asked['end'];
    expect($error)->toBeInstanceOf($way === 'stream' ? PrismStreamDecodeException::class : PrismException::class)
        ->and($error->getMessage())->toBe(match (true) {
            $way === 'stream' => 'Could not decode stream from '.REASON_NAMES[$provider].": the reply holds a function call but {$text}, so none of its calls ran",
            isset(REASON_OWN_TEXTS[$provider]) => REASON_OWN_TEXTS[$provider],
            default => REASON_NAMES[$provider].": the reply holds a function call but {$text}, so none of its calls ran.",
        })
        ->and([$asked['ran'], $asked['told'], $asked['sent']])->toBe([0, 0, 1]);

    if ($way === 'stream') {
        expect($error->streamFailureUsage())->not->toBeNull();
    }
}

dataset('replies that can hold a call', function (): iterable {
    foreach (array_keys(REASON_NAMES) as $provider) {
        yield "{$provider}, stream" => [$provider, 'stream'];
        yield "{$provider}, text" => [$provider, 'text'];
    }

    foreach (['mistral', 'openrouter', 'requesty', 'anthropic'] as $provider) {
        yield "{$provider}, structured" => [$provider, 'structured'];
    }
});

it('is an error when a reply holds a call and ends for a reason nobody knows', function (string $provider, string $way, string $reason, string $text, bool $approval): void {
    reasonExpectError(reasonAsk($provider, $way, $reason, approval: $approval), $provider, $way, $text);
})->with('replies that can hold a call')->with([
    'a new word' => ['a_new_reason', 'ended as "a_new_reason"'],
    'the older word for a call' => ['function_call', 'ended as "function_call"'],
    'a word of another form' => ['<b>new</b>', 'ended for an unknown reason'],
])->with(['runs by itself' => [false], 'needs approval' => [true]]);

dataset('no finish reason', ['left out' => [REASON_LEFT_OUT], 'null' => [null], 'empty' => ['']]);

it('is an error when a whole reply holds a call and gives no finish reason', function (string $provider, string $way, mixed $reason): void {
    reasonExpectError(reasonAsk($provider, $way, $reason), $provider, $way, 'gives no finish reason');
})->with(function (): iterable {
    foreach (array_diff(array_keys(REASON_NAMES), ['xai']) as $provider) {
        yield "{$provider}, text" => [$provider, 'text'];
    }

    foreach (['mistral', 'openrouter', 'requesty', 'anthropic'] as $provider) {
        yield "{$provider}, structured" => [$provider, 'structured'];
    }
})->with('no finish reason');

it('is an error when an Anthropic reply holds a call and its finish reason is no text', function (string $way): void {
    reasonExpectError(reasonAsk('anthropic', $way, ['end_turn']), 'anthropic', $way, 'ended for an unknown reason');
})->with(['text', 'structured']);

it('runs the call of a whole xAI reply that gives no finish reason', function (mixed $reason): void {
    expect(reasonAsk('xai', 'text', $reason)['ran'])->toBeGreaterThan(0);
})->with('no finish reason');

it('takes a whole reply without a call that gives no finish reason', function (string $provider, string $way, mixed $reason): void {
    $asked = reasonAsk($provider, $way, $reason, call: false);

    expect([$asked['end'], $asked['sent']])->toBe([FinishReason::Unknown, 1]);
})->with([
    'ollama, text' => ['ollama', 'text'], 'ollama, structured' => ['ollama', 'structured'],
    'deepseek, text' => ['deepseek', 'text'], 'deepseek, structured' => ['deepseek', 'structured'],
    'z, text' => ['z', 'text'], 'z, structured' => ['z', 'structured'],
    'azure, structured' => ['azure', 'structured'], 'qwen, structured' => ['qwen', 'structured'],
])->with('no finish reason');

it('says of a whole reply without a call that its finish reason is unknown', function (string $provider, mixed $reason): void {
    $error = reasonAsk($provider, 'text', $reason, call: false)['end'];

    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error->getMessage())->toBe(REASON_OWN_TEXTS[$provider]);
})->with(['azure', 'qwen'])->with('no finish reason');

it('takes a reply without a call that ends for a reason nobody knows', function (string $provider): void {
    $asked = reasonAsk($provider, 'stream', 'a_new_reason', call: false);

    expect($asked['end'])->toBeIn([FinishReason::Unknown, FinishReason::Other])
        ->and($asked['sent'])->toBe(1);
})->with(array_keys(REASON_NAMES));

it('keeps the reason of a reply that says why its call did not run', function (string $provider, string $reason, FinishReason $end, string $way): void {
    $asked = reasonAsk($provider, $way, $reason);

    expect([$asked['end'], $asked['ran'], $asked['sent']])->toBe([$end, 0, 1]);
})->with([
    'z, filtered' => ['z', 'content_filter', FinishReason::ContentFilter],
    'z, sensitive' => ['z', 'sensitive', FinishReason::ContentFilter],
    'z, the context is full' => ['z', 'model_context_window_exceeded', FinishReason::Length],
    'mistral, the context is full' => ['mistral', 'model_length', FinishReason::Length],
    'anthropic, declined' => ['anthropic', 'refusal', FinishReason::Refusal],
    'anthropic, the context is full' => ['anthropic', 'model_context_window_exceeded', FinishReason::Length],
])->with(['stream', 'text']);

it('reads the full context of a Mistral completion as Length', function (): void {
    config()->set('prism.providers.mistral.api_key', 'k');
    Http::fake(['*' => Http::response(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['content' => 'x'], 'finish_reason' => 'model_length']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);

    expect(Prism::fim()->using('mistral', 'm')->withPrompt('a')->asText()->finishReason)->toBe(FinishReason::Length);
});
