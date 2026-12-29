<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Gemini\Gemini;
use Prism\Prism\Providers\Mistral\Mistral;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Messages\UserMessage;

// A reply with status 200 whose body is no JSON object is an error that does
// not show the body. It is never an empty answer.

function withoutAnObjectAsk(string $provider, string $way): mixed
{
    $schema = new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']);
    $service = Prism::provider($provider);

    return match ($way) {
        'text' => Prism::text()->using($provider, 'm')->withPrompt('go')->asText(),
        'structured' => Prism::structured()->using($provider, 'm')->withSchema($schema)->withPrompt('go')->asStructured(),
        'embeddings' => Prism::embeddings()->using($provider, 'm')->fromInput('go')->asEmbeddings(),
        'cache' => $service instanceof Gemini ? $service->cache('m', [new UserMessage('go')], ttl: 60) : null,
        'ocr' => $service instanceof Mistral ? $service->ocr('m', Document::fromUrl('https://example.com/a.pdf')) : null,
    };
}

it('answers a body that is no object with an exception that does not show it', function (string $provider, string $way, string $message, string $body): void {
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    Http::fake(['*' => Http::response($body)])->preventStrayRequests();
    $error = null;

    try {
        withoutAnObjectAsk($provider, $way);
    } catch (Throwable $thrown) {
        $error = $thrown;
    }

    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error->getMessage())->toBe($message)
        ->and($error->getPrevious())->toBeNull()
        ->and($error->responseBody)->toBeNull();
    Http::assertSentCount(1);
})->with([
    'azure, text' => ['azure', 'text', 'Azure Error: Empty response'],
    'azure, structured' => ['azure', 'structured', 'Azure Error: Empty response'],
    'deepseek, text' => ['deepseek', 'text', 'DeepSeek Error: Empty response'],
    'deepseek, structured' => ['deepseek', 'structured', 'DeepSeek Error: Empty response'],
    'ollama, text' => ['ollama', 'text', 'Ollama Error: unknown'],
    'ollama, structured' => ['ollama', 'structured', 'Ollama Error: unknown'],
    'qwen, text' => ['qwen', 'text', 'Qwen Error: Empty response'],
    'qwen, structured' => ['qwen', 'structured', 'Qwen Error: Empty response'],
    'gemini, structured' => ['gemini', 'structured', 'Gemini Error: [unknown] unknown'],
    'gemini, cache' => ['gemini', 'cache', 'Gemini Error: [unknown] unknown'],
    'mistral, ocr' => ['mistral', 'ocr', 'Mistral Error: [unknown] unknown'],
    'openrouter, embeddings' => ['openrouter', 'embeddings', 'OpenRouter Error: Empty response'],
    'requesty, embeddings' => ['requesty', 'embeddings', 'Requesty Error: Empty response'],
])->with(['no JSON' => ['<html>private words</html>'], 'a text' => ['"private words"'], 'null' => ['null']]);
