<?php

declare(strict_types=1);

namespace Tests\Providers;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Qwen\Qwen;
use Prism\Prism\Providers\Replicate\Replicate;
use Prism\Prism\Providers\Requesty\Requesty;
use Prism\Prism\Providers\Vertex\Vertex;

it('keeps the request exception as the previous one on a 429', function (Provider $provider): void {
    $requestException = new RequestException(new Response(new PsrResponse(429, [], '{"error":{"message":"Out of credit"}}')));
    $thrown = null;

    try {
        $provider->handleRequestException('model', $requestException);
    } catch (PrismRateLimitedException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(PrismRateLimitedException::class)
        ->and($thrown->getPrevious())->toBe($requestException);
})->with([
    'azure' => [fn (): Provider => new Azure('https://azure.test', 'key', '2024-10-21')],
    'qwen' => [fn (): Provider => new Qwen('key', 'https://qwen.test')],
    'replicate' => [fn (): Provider => new Replicate('key', 'https://replicate.test')],
    'requesty' => [fn (): Provider => new Requesty('key', 'https://requesty.test')],
    'vertex' => [fn (): Provider => new Vertex('project', 'us-central1', 'token')],
]);

it('keeps it on a streamed Chat Completions request to OpenAI', function (): void {
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.openai.api_key', 'key');
    Http::fake(['*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429)])->preventStrayRequests();
    $thrown = null;

    try {
        iterator_to_array(Prism::text()->using('openai', 'gpt-4o')->withPrompt('Hi')->asStream(), false);
    } catch (PrismRateLimitedException $e) {
        $thrown = $e;
    }

    expect($thrown?->getPrevious())->toBeInstanceOf(RequestException::class)
        ->and($thrown->getPrevious()->response->json('error.code'))->toBe('insufficient_quota');
});
