<?php

declare(strict_types=1);

namespace Tests\Providers\Gemini;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
|--------------------------------------------------------------------------
| Several system prompts on Gemini and Vertex
|--------------------------------------------------------------------------
|
| The API takes one system_instruction with any number of parts. Each system
| prompt is one part, in the order given. One system prompt is sent exactly
| as before.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.gemini.api_key', 'test-key');
    config()->set('prism.providers.vertex.project_id', 'test-project');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 'test-access-token');
    Http::preventStrayRequests();
});

/** @return array<string, mixed> */
function systemPartsReply(string $text): array
{
    return [
        'candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
    ];
}

it('sends each system prompt as its own part, in order', function (string $provider, string $mode): void {
    $text = $mode === 'structured' ? '{"answer":"done"}' : 'done';
    Http::fake(['*' => $mode === 'stream'
        ? Http::response('data: '.json_encode(systemPartsReply($text))."\n\n", 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(systemPartsReply($text)),
    ]);

    $pending = $mode === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('answer', 'a')], ['answer']))
        : Prism::text();
    $pending = $pending->using($provider, 'gemini-2.5-flash')
        ->withSystemPrompts([new SystemMessage('First rule.'), new SystemMessage('Second rule.')])
        ->withPrompt('Go.');

    match ($mode) {
        'stream' => iterator_to_array($pending->asStream(), false),
        'structured' => $pending->asStructured(),
        default => $pending->asText(),
    };

    $body = Http::recorded()->first()[0]->data();

    expect($body['system_instruction'])->toBe(['parts' => [['text' => 'First rule.'], ['text' => 'Second rule.']]]);
})->with(['gemini', 'vertex'])->with(['text', 'structured', 'stream']);

it('maps one system prompt exactly as before', function (): void {
    $mapped = (new MessageMap([new UserMessage('Hi')], [new SystemMessage('Only rule.')]))();

    expect(json_encode($mapped))->toBe('{"contents":[{"role":"user","parts":[{"text":"Hi"}]}],"system_instruction":{"parts":[{"text":"Only rule."}]}}');
});

it('keys the Vertex stable prefix as before with one system prompt', function (): void {
    Cache::flush();
    Http::fake([
        '*cachedContents*' => Http::response(['name' => 'projects/test-project/locations/us-central1/cachedContents/123']),
        '*' => Http::response(systemPartsReply('done')),
    ]);

    $messages = [
        (new UserMessage('The manual'))->withCacheHint(CacheStability::Stable, ttl: '1h'),
        (new AssistantMessage('Understood.'))->withCacheHint(CacheStability::Stable),
        (new UserMessage('Question'))->withCacheHint(CacheStability::Volatile),
    ];
    $send = fn () => Prism::text()->using('vertex', 'gemini-2.5-flash')
        ->withSystemPrompt('Only rule.')
        ->withMessages($messages)
        ->withProviderOptions(['cacheStablePrefix' => true])
        ->asText();

    $send();
    $send();

    // The prefix map the cache key is derived from, as it was before several
    // system prompts were allowed: the system prompt is not part of it. The
    // key itself is scoped by the credential and endpoint as well, so it is
    // pinned by its content and by the second request reusing the resource.
    $prefix = '{"contents":[{"role":"user","parts":[{"text":"The manual"}]},{"role":"model","parts":[{"text":"Understood."}]}]}';

    expect(json_encode((new MessageMap(array_slice($messages, 0, 2), []))(), JSON_THROW_ON_ERROR))->toBe($prefix)
        ->and(Http::recorded(fn ($request): bool => str_contains((string) $request->url(), 'cachedContents')))->toHaveCount(1)
        ->and(Http::recorded(fn ($request): bool => ($request->data()['cachedContent'] ?? null) === 'projects/test-project/locations/us-central1/cachedContents/123'))->toHaveCount(2);
});
