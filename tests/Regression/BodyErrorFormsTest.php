<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Support\BodyError;

/*
 * Providers write an error into a body in many forms. Whatever holds something
 * is an error and is named; an error field whose values are all empty is none.
 */

const BODY_ERROR_CHAT = ['azure', 'deepseek', 'groq', 'mistral', 'openai chat', 'openrouter', 'requesty', 'xai', 'z'];

const BODY_ERROR_PROVIDERS = [...BODY_ERROR_CHAT, 'openai', 'anthropic', 'gemini', 'vertex', 'ollama', 'qwen', 'perplexity', 'replicate'];

function bodyErrorAnswer(string $provider): array
{
    $text = '{"a":"b"}';

    return match ($provider) {
        'openai' => ['id' => 'r', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        'anthropic' => ['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        'gemini', 'vertex' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
        'ollama' => ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $text], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1],
        'qwen' => ['output' => ['choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r'],
        'perplexity' => ['id' => 'r', 'model' => 'm', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]],
        'replicate' => ['id' => 'p', 'status' => 'succeeded', 'output' => $text],
        default => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
    };
}

function bodyErrorAsk(string $provider, string $way, array|string $body): mixed
{
    if ($provider === 'openai chat') {
        $provider = 'openai';
        config()->set('prism.providers.openai.api_format', 'chat_completions');
    }

    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body)])->preventStrayRequests();

    return match ($way) {
        'text' => Prism::text()->using($provider, 'a/b')->withPrompt('go')->asText(),
        'structured' => Prism::structured()->using($provider, 'a/b')->withPrompt('go')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured(),
        'stream' => iterator_to_array(Prism::text()->using($provider, 'a/b')->withPrompt('go')->asStream(), false),
    };
}

it('reads the answer beside an error field whose values are all empty', function (string $provider, string $way, mixed $error): void {
    expect(bodyErrorAsk($provider, $way, [...bodyErrorAnswer($provider), 'error' => $error])->text)
        ->toBe($provider === 'anthropic' && $way === 'structured' ? '' : '{"a":"b"}');
    Http::assertSentCount(1);
})->with(BODY_ERROR_PROVIDERS)->with(['text', 'structured'])->with([
    'null fields' => [['message' => null, 'code' => null]],
    'empty fields' => [['message' => '', 'type' => ' ', 'param' => null, 'details' => []]],
    'an empty object inside' => [['message' => null, 'metadata' => ['reasons' => [], 'raw' => null]]],
    'an empty object' => [[]],
]);

it('names an error in every form', function (string $provider, string $way, mixed $error, string $reason): void {
    $thrown = null;

    try {
        bodyErrorAsk($provider, $way, ['error' => $error]);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(PrismException::class)
        ->and($thrown->getMessage())->toContain($reason)->not->toContain('SENT BY THE USER')->not->toMatch('/(:|[a-z\[]\])\s*$/');
    Http::assertSentCount(1);
})->with(BODY_ERROR_PROVIDERS)->with(['text', 'structured'])->with([
    'an object' => [['message' => 'THE_REASON', 'type' => 't', 'code' => 'c'], 'THE_REASON'],
    'a text' => ['THE_REASON', 'THE_REASON'],
    'a list of texts' => [['message' => ['FIRST', 'SECOND'], 'type' => 't'], 'FIRST, SECOND'],
    'a list of fields' => [['message' => [['type' => 'missing', 'msg' => 'THE_REASON', 'input' => 'SENT BY THE USER']]], 'THE_REASON'],
    'only a code' => [['message' => null, 'code' => 'c1'], ''],
    'only a type' => [['message' => '', 'type' => 't1'], ''],
    'only a number' => [['code' => 500], ''],
    'a type that is a list' => [['message' => 'THE_REASON', 'type' => ['t'], 'code' => ['c']], 'THE_REASON'],
]);

it('says why a Replicate run without an error text failed', function (string $way, string $status, ?string $error, string $message): void {
    expect(fn (): mixed => bodyErrorAsk('replicate', $way, ['id' => 'p', 'status' => $status, 'output' => null, 'error' => $error]))
        ->toThrow(PrismException::class, $message);
})->with(['text', 'structured'])->with([
    ['failed', null, 'Replicate prediction failed: Unknown error'],
    ['failed', ' ', 'Replicate prediction failed: Unknown error'],
    ['canceled', null, 'Replicate prediction failed: the run was canceled'],
    ['canceled', 'THE_REASON', 'Replicate prediction failed: THE_REASON'],
]);

it('names an error of a stream in every form', function (string $provider, mixed $error, string $reason): void {
    $chunk = ['error' => $error, ...in_array($provider, ['gemini', 'vertex', 'ollama'], true) ? [] : ['id' => 'c', 'model' => 'm', 'choices' => []]];
    $events = bodyErrorAsk($provider, 'stream', ($provider === 'ollama' ? '' : 'data: ').json_encode($chunk)."\n\n");

    expect(collect($events)->whereInstanceOf(ErrorEvent::class)->first()?->message)->toBe($reason);
})->with([...BODY_ERROR_CHAT, 'gemini', 'vertex', 'ollama', 'qwen'])->with([
    'an object' => [['message' => 'THE_REASON', 'type' => 't'], 'THE_REASON'],
    'a text' => ['THE_REASON', 'THE_REASON'],
    'a list of texts' => [['message' => ['FIRST', 'SECOND']], 'FIRST, SECOND'],
    'only a code' => [['message' => null, 'code' => 'c1'], 'No error message provided'],
]);

it('takes nothing but the message out of an error with parts', function (mixed $error, ?string $message): void {
    expect(BodyError::message(['error' => $error]))->toBe($message);
})->with([
    [null, null], [false, null], ['', null], ['  ', null], [[], null], [[[], [null]], null],
    [true, 'Unknown error'], [['code' => 1], 'Unknown error'], [['message' => ['input' => 'x']], 'Unknown error'],
    [['message' => 5], '5'], [[['message' => 'a'], 'b'], 'a, b'],
]);

it('refuses an answer that holds an error all the same', function (string $provider, string $way, mixed $error, string $reason): void {
    $body = [...bodyErrorAnswer($provider), ...($provider === 'perplexity' ? ['status' => 'completed'] : []), 'error' => $error];
    $body = $provider === 'perplexity' && $way === 'stream' ? 'data: '.json_encode(['type' => 'response.completed', 'response' => $body])."\n\n" : $body;

    expect(fn (): mixed => bodyErrorAsk($provider, $way, $body))->toThrow(PrismException::class, $reason);
})->with(['replicate', 'perplexity'])->with(['text', 'structured', 'stream'])->with([
    'an object' => [['message' => 'THE_REASON', 'code' => 'c'], 'THE_REASON'],
    'a text' => ['THE_REASON', 'THE_REASON'],
    'a list of texts' => [['message' => ['FIRST', 'SECOND']], 'FIRST, SECOND'],
    'only a code' => [['message' => null, 'code' => 'c1'], 'error'],
]);

it('streams an answer beside an error field whose values are all empty', function (string $provider, mixed $error): void {
    $body = [...bodyErrorAnswer($provider), ...($provider === 'perplexity' ? ['status' => 'completed'] : []), 'error' => $error];
    $events = collect(bodyErrorAsk($provider, 'stream', $provider === 'perplexity'
        ? 'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => '{"a":"b"}', 'error' => $error])."\n\ndata: ".json_encode(['type' => 'response.completed', 'response' => $body])."\n\n"
        : $body));

    expect($events->whereInstanceOf(ErrorEvent::class)->all())->toBe([])
        ->and($events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''))->toBe('{"a":"b"}');
})->with(['replicate', 'perplexity'])->with(['null' => [null], 'no text' => [''], 'a list' => [[]], 'null fields' => [['message' => null, 'code' => null]]]);

it('reads the error of a Replicate stream at its end', function (string $done, ?string $message): void {
    config()->set('prism.providers.replicate.api_key', 'k');
    Http::fake([
        'streaming.api.replicate.com/*' => Http::response("event: output\ndata: Hi\n\nevent: done\ndata: {$done}\n\n"),
        '*' => Http::response(['id' => 'p', 'status' => 'starting', 'urls' => ['stream' => 'https://streaming.api.replicate.com/v1/p']]),
    ])->preventStrayRequests();
    $thrown = null;

    try {
        iterator_to_array(Prism::text()->using('replicate', 'a/b')->withPrompt('go')->asStream(), false);
    } catch (PrismException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe($message);
})->with([
    'an error' => ['{"status":"succeeded","error":"THE_REASON"}', 'Replicate prediction failed: THE_REASON'],
    'an error alone' => ['{"error":{"message":"THE_REASON"}}', 'Replicate prediction failed: THE_REASON'],
    'an empty error' => ['{"status":"succeeded","error":{"message":null}}', null],
    'nothing' => ['{}', null],
]);

it('reports an error that comes after the end of a Perplexity run', function (string $field): void {
    $run = [...bodyErrorAnswer('perplexity'), 'status' => 'completed'];
    $late = $field === 'chunk' ? ['error' => ['message' => 'THE_REASON', 'type' => 't']] : ['type' => 'response.completed', 'response' => [...$run, 'error' => ['message' => 'THE_REASON']]];
    $told = '';

    try {
        $events = bodyErrorAsk('perplexity', 'stream', 'data: '.json_encode(['type' => 'response.completed', 'response' => $run])."\n\ndata: ".json_encode($late)."\n\ndata: ".json_encode($late)."\n\n");
        $told = collect($events)->whereInstanceOf(ErrorEvent::class)->sole()->message;
    } catch (PrismException $e) {
        $told = $e->getMessage();
    }

    expect($told)->toContain('THE_REASON');
})->with(['chunk', 'run']);
