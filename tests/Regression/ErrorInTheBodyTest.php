<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/*
 * A provider can answer with status 200 and an error in the body. The error is
 * named, after one request. It is never an empty answer or an error of PHP.
 */

function errorInTheBodyAsk(string $provider, string $way, array $body): mixed
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body)])->preventStrayRequests();

    return $way === 'text'
        ? Prism::text()->using($provider, 'a/b')->withPrompt('go')->withMaxSteps(3)->asText()
        : Prism::structured()->using($provider, 'a/b')->withPrompt('go')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured();
}

it('names an error that comes with status 200', function (string $provider, string $way, mixed $error, string $message): void {
    $thrown = null;

    try {
        errorInTheBodyAsk($provider, $way, ['error' => $error]);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(PrismException::class)
        ->and($thrown->getMessage())->toBe($message);
    Http::assertSentCount(1);
})->with(function (): Generator {
    $object = ['message' => 'THE_REASON', 'type' => 'server_error', 'code' => 'c1'];

    foreach (['text', 'structured'] as $way) {
        foreach (['deepseek' => 'DeepSeek', 'z' => 'Z'] as $provider => $name) {
            yield "{$provider}, {$way}, an object" => [$provider, $way, $object, "{$name} Error: THE_REASON"];
            yield "{$provider}, {$way}, a text" => [$provider, $way, 'THE_REASON', "{$name} Error: THE_REASON"];
            yield "{$provider}, {$way}, no message" => [$provider, $way, ['code' => 'c1'], "{$name} Error: Unknown error"];
        }

        yield "mistral, {$way}, an object" => ['mistral', $way, $object, 'Mistral Error: [server_error] THE_REASON'];
        yield "mistral, {$way}, a text" => ['mistral', $way, 'THE_REASON', 'Mistral Error: [unknown] THE_REASON'];
        yield "mistral, {$way}, no message" => ['mistral', $way, ['code' => 'c1'], 'Mistral Error: [unknown] unknown'];
        yield "perplexity, {$way}, an object" => ['perplexity', $way, $object, 'Perplexity Error [200]: server_error; code=c1; THE_REASON; request_id=not provided by provider'];
        yield "perplexity, {$way}, a text" => ['perplexity', $way, 'THE_REASON', 'Perplexity Error [200]: THE_REASON; request_id=not provided by provider'];
        yield "perplexity, {$way}, no message" => ['perplexity', $way, ['code' => 'c1'], 'Perplexity Error [200]: code=c1; provider returned no error message; request_id=not provided by provider'];
        yield "replicate, {$way}, a text" => ['replicate', $way, 'THE_REASON', 'Replicate prediction failed: THE_REASON'];
        yield "replicate, {$way}, an object" => ['replicate', $way, $object, 'Replicate prediction failed: THE_REASON'];
    }
});

it('names the error of a failed Replicate prediction', function (string $way, string $status, ?string $error, string $message): void {
    expect(fn (): mixed => errorInTheBodyAsk('replicate', $way, ['id' => 'p', 'status' => $status, 'output' => null, 'error' => $error]))
        ->toThrow(PrismException::class, $message);
    Http::assertSentCount(1);
})->with(['text', 'structured'])->with([
    'failed' => ['failed', 'THE_REASON', 'Replicate prediction failed: THE_REASON'],
    'canceled' => ['canceled', null, 'Replicate prediction failed: '],
]);

it('reads an answer with an empty error field as before', function (string $provider, string $way, mixed $error): void {
    $text = '{"a":"b"}';
    $body = match ($provider) {
        'perplexity' => ['id' => 'r', 'model' => 'm', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]],
        'replicate' => ['id' => 'p', 'status' => 'succeeded', 'output' => $text],
        default => ['id' => 'c', 'model' => 'm', 'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
    };

    expect(errorInTheBodyAsk($provider, $way, [...$body, 'error' => $error])->text)->toBe($text);
    Http::assertSentCount(1);
})->with(['deepseek', 'z', 'mistral', 'perplexity', 'replicate'])->with(['text', 'structured'])->with(['null' => [null], 'an empty text' => ['']]);
