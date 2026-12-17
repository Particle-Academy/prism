<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\ProviderTool;
use Throwable;

/*
|--------------------------------------------------------------------------
| Provider tools are sent, or the request is refused before sending
|--------------------------------------------------------------------------
|
| A request that asks for provider tools either carries them, or fails before
| anything is sent with `provider_tools_unsupported`. It never goes out
| without them. And a provider tool's options cannot replace the `type` or
| `name` the tool declares. Judged on what goes out.
|
*/

/** @return list<string> */
function providerToolProviders(): array
{
    return ['anthropic', 'openai', 'openai-chat', 'azure', 'deepseek', 'gemini', 'vertex', 'groq', 'mistral', 'ollama', 'openrouter', 'perplexity', 'qwen', 'replicate', 'requesty', 'xai', 'z'];
}

/**
 * @param  list<ProviderTool>  $tools
 */
function sendWithProviderTools(string $label, string $mode, array $tools): ?Throwable
{
    config()->set('prism.providers.openai.api_format', $label === 'openai-chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://azure.test/openai');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 'fake');
    config()->set('prism.providers.replicate.polling_interval', 1);
    config()->set('prism.providers.replicate.max_wait_time', 1);

    foreach (['openai', 'anthropic', 'gemini', 'groq', 'mistral', 'openrouter', 'requesty', 'deepseek', 'qwen', 'xai', 'z', 'azure', 'perplexity', 'replicate'] as $name) {
        config()->set("prism.providers.$name.api_key", 'fake');
    }

    $provider = $label === 'openai-chat' ? 'openai' : $label;
    $model = $label === 'perplexity' ? 'openai/m' : 'm';
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    try {
        if ($mode === 'structured') {
            Prism::structured()->using($provider, $model)->withProviderTools($tools)->withPrompt('go')
                ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))
                ->asStructured();
        } elseif ($mode === 'stream') {
            foreach (Prism::text()->using($provider, $model)->withProviderTools($tools)->withPrompt('go')->asStream() as $event) {
                // drain
            }
        } else {
            Prism::text()->using($provider, $model)->withProviderTools($tools)->withPrompt('go')->asText();
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('sends the provider tools, or refuses before sending', function (string $label, string $mode): void {
    $error = sendWithProviderTools($label, $mode, [new ProviderTool('probe_search_tool', 'probe_search')]);

    if (Http::recorded()->isEmpty()) {
        expect($error)->toBeInstanceOf(PrismException::class)
            ->and($error?->errorCode())->toBe('provider_tools_unsupported');

        return;
    }

    expect(Http::recorded()->first()[0]->body())->toContain('probe_search_tool');
})->with(providerToolProviders())->with(['text', 'structured', 'stream']);

it('refuses Mistral provider tools before sending anything', function (string $mode): void {
    $error = sendWithProviderTools('mistral', $mode, [new ProviderTool('web_search')]);

    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error?->errorCode())->toBe('provider_tools_unsupported');
})->with(['text', 'structured', 'stream']);

it('refuses a provider tool option that would replace the declared type or name', function (string $label, string $key, string $mode): void {
    $error = sendWithProviderTools($label, $mode, [new ProviderTool('web_search_20250305', 'web_search', [$key => 'other', 'max_uses' => 1])]);

    Http::assertNothingSent();
    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error?->errorCode())->toBe('reserved_provider_tool_option');
})->with([
    'anthropic type' => ['anthropic', 'type'],
    'anthropic name' => ['anthropic', 'name'],
    'openai type' => ['openai', 'type'],
])->with(['text', 'structured', 'stream']);

it('sends the declared type and name with the other options', function (string $mode): void {
    sendWithProviderTools('anthropic', $mode, [new ProviderTool('web_search_20250305', 'web_search', ['max_uses' => 1])]);

    expect(Http::recorded()->first()[0]->data()['tools'][0])->toBe(['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 1]);
})->with(['text', 'structured', 'stream']);
