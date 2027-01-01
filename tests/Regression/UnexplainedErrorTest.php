<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Support\BodyError;

/*
 * An error field that gives no reason is none beside an answer. Where nothing
 * else came, the reply failed.
 */

const UNEXPLAINED_CHAT = ['azure', 'deepseek', 'groq', 'mistral', 'openai chat', 'openrouter', 'requesty', 'xai', 'z'];

const UNEXPLAINED_PROVIDERS = [...UNEXPLAINED_CHAT, 'openai', 'anthropic', 'gemini', 'vertex', 'ollama', 'qwen', 'perplexity', 'replicate'];

const UNEXPLAINED_ERRORS = [
    'null fields' => [['message' => null, 'code' => null]],
    'a code of 0' => [['code' => 0, 'message' => '']],
    'an empty object' => [[]],
    'a blank text' => [' '],
];

function unexplainedAsk(string $provider, string $way, array|string $body): mixed
{
    if ($provider === 'openai chat') {
        $provider = 'openai';
        config()->set('prism.providers.openai.api_format', 'chat_completions');
    }

    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body)])->preventStrayRequests();

    return match ($way) {
        'text' => Prism::text()->using($provider, 'a/b')->withPrompt('go')->asText(),
        'structured' => Prism::structured()->using($provider, 'a/b')->withPrompt('go')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured(),
        'stream' => collect(iterator_to_array(Prism::text()->using($provider, 'a/b')->withPrompt('go')->asStream(), false)),
    };
}

/** @param  list<array<string, mixed>>  $chunks */
function unexplainedStream(string $provider, array $chunks): string
{
    $body = implode('', array_map(fn (array $chunk): string => ($provider === 'ollama' ? '' : 'data: ').json_encode($chunk)."\n\n", $chunks));

    return $body.(in_array($provider, UNEXPLAINED_CHAT, true) ? "data: [DONE]\n\n" : '');
}

it('throws when an error without a reason is all a reply holds', function (string $provider, string $way, mixed $error, array $beside): void {
    $thrown = null;

    try {
        unexplainedAsk($provider, $way, [...$beside, 'error' => $error]);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(PrismException::class)
        ->and($thrown->getMessage())->toMatch('/unknown|could not be read|no error/i')->not->toMatch('/(:|\])\s*$/');
    Http::assertSentCount(1);
})->with(UNEXPLAINED_PROVIDERS)->with(['text', 'structured'])->with(UNEXPLAINED_ERRORS)->with([
    'alone' => [[]],
    'beside an empty answer' => [['choices' => [], 'candidates' => [], 'output' => null, 'content' => [], 'message' => '']],
]);

it('ends a stream as failed when an error without a reason is all it holds', function (string $provider, mixed $error): void {
    $events = unexplainedAsk($provider, 'stream', unexplainedStream($provider, [
        ['error' => $error],
        ['error' => $error, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 0, 'total_tokens' => 1]],
    ]));

    expect($events->whereInstanceOf(ErrorEvent::class)->sole()->message)->not->toBe('')
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Error);
})->with([...UNEXPLAINED_CHAT, 'gemini', 'vertex', 'ollama', 'qwen', 'perplexity'])->with(UNEXPLAINED_ERRORS);

it('reads the answer of a stream that also holds an error without a reason', function (string $provider, mixed $error, bool $beside): void {
    $chunks = match ($provider) {
        'gemini', 'vertex' => [['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Hi']]], 'finishReason' => 'STOP']]]],
        'ollama' => [['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'Hi'], 'done' => false], ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop']],
        'qwen' => [['output' => ['choices' => [['message' => ['content' => 'Hi'], 'finish_reason' => 'null']]]], ['output' => ['choices' => [['message' => ['content' => ''], 'finish_reason' => 'stop']]]]],
        default => [['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['content' => 'Hi'], 'finish_reason' => null]]], ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]]],
    };
    $events = unexplainedAsk($provider, 'stream', unexplainedStream($provider, $beside
        ? array_map(fn (array $chunk): array => [...$chunk, 'error' => $error], $chunks)
        : [['error' => $error], ...$chunks]));

    expect($events->whereInstanceOf(ErrorEvent::class)->all())->toBe([])
        ->and($events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''))->toBe('Hi')
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop);
})->with([...UNEXPLAINED_CHAT, 'gemini', 'vertex', 'ollama', 'qwen'])->with(UNEXPLAINED_ERRORS)->with(['in a chunk of its own' => false, 'beside the answer' => true]);

it('keeps text without a finish reason beside an error without a reason', function (string $provider): void {
    $events = unexplainedAsk($provider, 'stream', unexplainedStream($provider, [
        ['error' => ['message' => null]],
        ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['content' => 'Hi'], 'finish_reason' => null]]],
    ]));

    expect($events->whereInstanceOf(ErrorEvent::class)->all())->toBe([])
        ->and($events->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop);
})->with(['deepseek', 'groq', 'mistral', 'openai chat', 'openrouter', 'requesty', 'xai', 'z']);

it('tells the error of an Ollama stream whose only line is its end', function (): void {
    $events = unexplainedAsk('ollama', 'stream', unexplainedStream('ollama', [['error' => ['message' => null], 'done' => true, 'done_reason' => 'stop']]));

    expect($events->whereInstanceOf(ErrorEvent::class)->sole()->message)->toBe('No error message provided');
});

it('ends an Ollama stream well when its last line holds only an error without a reason and an answer came', function (array $message, string $type): void {
    config()->set('prism.providers.ollama.api_key', 'k');
    Http::fakeSequence()
        ->push(unexplainedStream('ollama', [['model' => 'm', 'message' => ['role' => 'assistant', ...$message], 'done' => false], ['error' => ['message' => null], 'done' => true, 'done_reason' => 'stop']]))
        ->push(unexplainedStream('ollama', [['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'Done'], 'done' => true, 'done_reason' => 'stop']]));
    Http::preventStrayRequests();
    $tool = Tool::as('pay')->for('t')->using(fn (): string => 'PAID');
    $events = collect(iterator_to_array(Prism::text()->using('ollama', 'm')->withTools([$tool])->withMaxSteps(2)->withPrompt('go')->asStream(), false));

    expect($events->whereInstanceOf(ErrorEvent::class)->all())->toBe([])
        ->and($events->whereInstanceOf($type)->count())->toBe(1);
})->with([
    'text' => [['content' => 'Hi'], TextDeltaEvent::class],
    'thinking' => [['content' => '', 'thinking' => 'Hm'], ThinkingEvent::class],
    'a call' => [['content' => '', 'tool_calls' => [['function' => ['name' => 'pay', 'arguments' => []]]]], ToolResultEvent::class],
]);

it('forgets an error without a reason with its step', function (): void {
    config()->set('prism.providers.xai.api_key', 'k');
    Http::fakeSequence()
        ->push(unexplainedStream('xai', [['error' => ['message' => null]], ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{}']]]], 'finish_reason' => 'tool_calls']]]]))
        ->push(unexplainedStream('xai', [['id' => 'c', 'model' => 'm', 'choices' => [], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 0, 'total_tokens' => 1]]]));
    Http::preventStrayRequests();
    $tool = Tool::as('pay')->for('t')->using(fn (): string => 'PAID');
    $events = collect(iterator_to_array(Prism::text()->using('xai', 'm')->withTools([$tool])->withMaxSteps(2)->withPrompt('go')->asStream(), false));

    expect($events->whereInstanceOf(ToolResultEvent::class)->count())->toBe(1)
        ->and($events->whereInstanceOf(ErrorEvent::class)->all())->toBe([]);
});

it('throws the real error of a Perplexity run whose answer was streamed', function (): void {
    expect(fn (): mixed => unexplainedAsk('perplexity', 'stream', unexplainedStream('perplexity', [
        ['type' => 'response.output_text.delta', 'delta' => 'Hi'],
        ['type' => 'response.completed', 'response' => ['id' => 'r', 'status' => 'completed', 'output' => [], 'error' => ['message' => 'THE_REASON']]],
    ])))->toThrow(PrismException::class, 'THE_REASON');
});

it('fails a Replicate run that succeeded with nothing but an error field', function (string $way, mixed $output, bool $fails): void {
    $ask = fn (): mixed => unexplainedAsk('replicate', $way, ['id' => 'p', 'status' => 'succeeded', 'output' => $output, 'error' => ['message' => null]]);

    $fails ? expect($ask)->toThrow(PrismException::class, 'Replicate prediction failed: Unknown error') : expect($ask()->text)->toBe('{"a":"b"}');
})->with(['text', 'structured'])->with([[null, true], ['', true], ['{"a":"b"}', false], [['{"a":', '"b"}'], false]]);

it('fails a Replicate run that succeeded with a blank error and no output', function (string $way, ?string $output, bool $fails): void {
    config()->set('prism.providers.replicate.polling_interval', 0);
    $ask = fn (): mixed => unexplainedAsk('replicate', $way, ['id' => 'p', 'status' => 'succeeded', 'output' => $output, 'error' => ' ']);

    $fails ? expect($ask)->toThrow(PrismException::class, 'Replicate prediction failed: Unknown error') : expect($ask())->not->toBeNull();
})->with(['text', 'structured', 'stream'])->with([[null, true], ['{"a":"b"}', false]]);

it('throws in text and structured when a reply holds no answer', function (string $provider, array $body, string $message, string $way): void {
    $usage = ['input_tokens' => 1, 'output_tokens' => 0, 'prompt_tokens' => 1, 'completion_tokens' => 0];

    expect(fn (): mixed => unexplainedAsk($provider, $way, [...$body, 'usage' => $usage]))->toThrow(PrismException::class, $message);
})->with([
    'qwen' => ['qwen', ['request_id' => 'r', 'output' => [], 'code' => '', 'message' => ''], 'Qwen: unknown finish reason'],
    'qwen without choices' => ['qwen', ['request_id' => 'r', 'output' => ['choices' => []], 'code' => '', 'message' => ''], 'Qwen: unknown finish reason'],
    'azure' => ['azure', ['id' => 'r', 'model' => 'm', 'choices' => [], 'error' => null], 'Azure: unknown finish reason'],
    'azure without choices' => ['azure', ['id' => 'r', 'model' => 'm'], 'Azure: unknown finish reason'],
    'openai chat without choices' => ['openai chat', ['id' => 'r', 'model' => 'm'], 'OpenAI: unhandled finish reason'],
    'openai chat' => ['openai chat', ['id' => 'r', 'model' => 'm', 'choices' => [], 'error' => null], 'OpenAI: unhandled finish reason'],
])->with(['text', 'structured']);

it('tells an error without a reason at the end of a Replicate stream', function (string $output, ?string $message): void {
    config()->set('prism.providers.replicate.api_key', 'k');
    Http::fake([
        'streaming.api.replicate.com/*' => Http::response("{$output}event: done\ndata: {\"error\":{\"message\":null}}\n\n"),
        '*' => Http::response(['id' => 'p', 'status' => 'starting', 'urls' => ['stream' => 'https://streaming.api.replicate.com/v1/p']]),
    ])->preventStrayRequests();
    $thrown = null;

    try {
        iterator_to_array(Prism::text()->using('replicate', 'a/b')->withPrompt('go')->asStream(), false);
    } catch (PrismException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe($message);
})->with([['', 'Replicate prediction failed: Unknown error'], ["event: output\ndata: Hi\n\n", null]]);

it('reads a Perplexity run whose answer was streamed, and fails one without', function (string $text, bool $fails): void {
    $ask = fn (): mixed => unexplainedAsk('perplexity', 'stream', unexplainedStream('perplexity', [
        ['type' => 'response.output_text.delta', 'delta' => $text],
        ['type' => 'response.completed', 'response' => ['id' => 'r', 'status' => 'completed', 'output' => [], 'error' => ['message' => null, 'code' => null]]],
    ]));

    $fails ? expect($ask)->toThrow(PrismException::class) : expect($ask()->whereInstanceOf(StreamEndEvent::class)->sole()->finishReason)->toBe(FinishReason::Stop);
})->with([['Hi', false], ['', true]]);

it('decides by what stands beside the error field', function (mixed $body, bool $fails): void {
    expect(BodyError::endsReply($body))->toBe($fails)
        ->and(BodyError::messageOfReply($body))->toBe($fails ? 'Unknown error' : null);
})->with([
    [['error' => null], false], [['error' => false], false], [['error' => ''], false], [['error' => 0], false], [['error' => '0'], false], [[], false], [null, false],
    [['error' => []], true], [['error' => ' '], true], [['error' => ['code' => 0]], true], [['error' => ['code' => 1], 'choices' => [1]], true],
    [['error' => [], 'choices' => [1]], false], [['error' => [], 'choices' => []], true], [['error' => [], 'output' => 'x'], false], [['error' => [], 'output' => ' '], true],
    [['error' => [], 'message' => ['content' => '']], false], [['error' => [], 'message' => 'x'], true], [['error' => [], 'id' => 'x'], true],
]);

it('takes the id of a file or a batch for an answer', function (): void {
    expect(BodyError::endsReply(['error' => [], 'id' => 'file_1'], 'id'))->toBeFalse()
        ->and(BodyError::endsReply(['error' => [], 'id' => ''], 'id'))->toBeTrue();
});
