<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Throwable;

/*
|--------------------------------------------------------------------------
| Every system prompt reaches the provider, in every mode
|--------------------------------------------------------------------------
|
| Text, structured and stream requests carry the same system prompts. Judged
| on the first request each sends: both prompts' text is in its body.
|
*/

/** @return list<string> */
function systemPromptProviders(): array
{
    return ['anthropic', 'openai', 'openai-chat', 'azure', 'deepseek', 'gemini', 'vertex', 'groq', 'mistral', 'ollama', 'openrouter', 'perplexity', 'qwen', 'replicate', 'requesty', 'xai', 'z'];
}

function sendWithSystemPrompts(string $label, string $mode): ?Throwable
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
    $prompts = [new SystemMessage('First rule: be brief.'), new SystemMessage('Second rule: answer in French.')];

    try {
        if ($mode === 'structured') {
            Prism::structured()->using($provider, $model)->withSystemPrompts($prompts)->withPrompt('go')
                ->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))
                ->asStructured();
        } elseif ($mode === 'stream') {
            foreach (Prism::text()->using($provider, $model)->withSystemPrompts($prompts)->withPrompt('go')->asStream() as $event) {
                // drain
            }
        } else {
            Prism::text()->using($provider, $model)->withSystemPrompts($prompts)->withPrompt('go')->asText();
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('sends every system prompt', function (string $label, string $mode): void {
    $error = sendWithSystemPrompts($label, $mode);

    expect(Http::recorded())->not->toBeEmpty($label.' '.$mode.' sent nothing: '.($error?->getMessage() ?? ''));
    $body = Http::recorded()->first()[0]->body();

    expect($body)->toContain('First rule: be brief.')
        ->and($body)->toContain('Second rule: answer in French.');
})->with(systemPromptProviders())->with(['text', 'structured', 'stream']);

it('sends Replicate the system prompts as input.system_prompt, one paragraph each, in every mode', function (string $mode): void {
    sendWithSystemPrompts('replicate', $mode);

    expect(Http::recorded()->first()[0]->data()['input']['system_prompt'] ?? null)
        ->toBe("First rule: be brief.\n\nSecond rule: answer in French.");
})->with(['text', 'structured', 'stream']);
