<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/*
|--------------------------------------------------------------------------
| G-391.2: prompt cache routing for OpenAI and Mistral, read on the wire
|--------------------------------------------------------------------------
|
| Both bodies are allowlists, so an option they do not carry is dropped with
| nothing reporting it. These tests send through Prism and read what was sent:
| the key and retention arrive when valid, and an invalid value stops the
| request before anything is sent.
|
*/

function openAiResponsesOk(): array
{
    return [
        'id' => 'resp_1',
        'object' => 'response',
        'model' => 'gpt-5.5',
        'status' => 'completed',
        'output' => [[
            'type' => 'message',
            'id' => 'msg_1',
            'role' => 'assistant',
            'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => '{"value":"ok"}', 'annotations' => []]],
        ]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ];
}

function chatCompletionOk(array $usage = ['prompt_tokens' => 10, 'completion_tokens' => 2]): array
{
    return [
        'id' => 'chatcmpl-1',
        'object' => 'chat.completion',
        'model' => 'model',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '{"value":"ok"}'], 'finish_reason' => 'stop']],
        'usage' => $usage,
    ];
}

function onlyBody(): array
{
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(1);

    /** @var ClientRequest $request */
    $request = $recorded[0][0];

    return $request->data();
}

function cacheSchema(): ObjectSchema
{
    return new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']);
}

describe('OpenAI', function (): void {
    beforeEach(function (): void {
        config()->set('prism.providers.openai.api_key', 'sk-test');
    });

    it('sends prompt_cache_key and retention on the Responses API', function (string $mode): void {
        config()->set('prism.providers.openai.api_format', 'responses');
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(openAiResponsesOk())]);

        $options = ['prompt_cache_key' => 'tenant-7:agent-2', 'prompt_cache_retention' => '24h'];

        if ($mode === 'structured') {
            Prism::structured()->using(Provider::OpenAI, 'gpt-5.5')->withSchema(cacheSchema())->withPrompt('hi')->withProviderOptions($options)->asStructured();
        } else {
            Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->withProviderOptions($options)->asText();
        }

        $body = onlyBody();
        expect($body['prompt_cache_key'])->toBe('tenant-7:agent-2')
            ->and($body['prompt_cache_retention'])->toBe('24h');
    })->with(['text', 'structured']);

    it('sends prompt_cache_key on Chat Completions and reads cache writes back', function (): void {
        config()->set('prism.providers.openai.api_format', 'chat_completions');
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(chatCompletionOk([
            'prompt_tokens' => 100,
            'completion_tokens' => 2,
            'prompt_tokens_details' => ['cached_tokens' => 60, 'cache_write_tokens' => 30],
        ]))]);

        $response = Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')
            ->withProviderOptions(['prompt_cache_key' => 'k', 'prompt_cache_retention' => 'in_memory'])
            ->asText();

        $body = onlyBody();
        expect($body['prompt_cache_key'])->toBe('k')
            ->and($body['prompt_cache_retention'])->toBe('in_memory')
            ->and($response->usage->cacheReadInputTokens)->toBe(60)
            ->and($response->usage->cacheWriteInputTokens)->toBe(30)
            ->and($response->usage->promptTokens)->toBe(10);
    });

    it('sends prompt_cache_key and retention on a Chat Completions stream', function (): void {
        config()->set('prism.providers.openai.api_format', 'chat_completions');
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(
            'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'gpt-5.5', 'choices' => [['index' => 0, 'delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]])."\n\n"
            .'data: '.json_encode(['id' => 'c', 'object' => 'chat.completion.chunk', 'model' => 'gpt-5.5', 'choices' => [], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])."\n\ndata: [DONE]\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        )]);

        foreach (Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')
            ->withProviderOptions(['prompt_cache_key' => 'tenant-7', 'prompt_cache_retention' => '24h'])->asStream() as $ignored) {
            // Drain.
        }

        $body = onlyBody();
        expect($body['stream'])->toBeTrue()
            ->and($body['prompt_cache_key'])->toBe('tenant-7')
            ->and($body['prompt_cache_retention'])->toBe('24h');
    });

    it('sends neither field when unset', function (): void {
        config()->set('prism.providers.openai.api_format', 'responses');
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(openAiResponsesOk())]);

        Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->asText();

        expect(onlyBody())->not->toHaveKey('prompt_cache_key')->not->toHaveKey('prompt_cache_retention');
    });

    it('refuses an invalid value before sending', function (array $options, string $format): void {
        config()->set('prism.providers.openai.api_format', $format);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(openAiResponsesOk())]);

        expect(fn () => Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->withProviderOptions($options)->asText())
            ->toThrow(PrismException::class, 'prompt_cache');

        Http::assertNothingSent();
    })->with([
        '65 characters' => [['prompt_cache_key' => str_repeat('k', 65)]],
        'empty' => [['prompt_cache_key' => '']],
        'not a string' => [['prompt_cache_key' => ['k']]],
        'unknown retention' => [['prompt_cache_retention' => 'forever']],
        'invalid UTF-8' => [['prompt_cache_key' => "k\xC3"]],
        '65 code points of a multibyte character' => [['prompt_cache_key' => str_repeat('é', 65)]],
    ])->with(['responses', 'chat_completions']);

    it('accepts 64 multibyte code points and names refusals invalid_provider_option', function (): void {
        config()->set('prism.providers.openai.api_format', 'responses');
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(openAiResponsesOk())]);

        Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->withProviderOptions(['prompt_cache_key' => str_repeat('é', 64)])->asText();
        expect(onlyBody()['prompt_cache_key'])->toBe(str_repeat('é', 64));

        try {
            Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->withProviderOptions(['prompt_cache_retention' => 'forever'])->asText();
            $this->fail('expected a refusal');
        } catch (PrismException $e) {
            expect($e->errorCode())->toBe('invalid_provider_option');
        }
    });
});

describe('Mistral', function (): void {
    beforeEach(function (): void {
        config()->set('prism.providers.mistral.api_key', 'mistral-test');
    });

    it('sends prompt_cache_key on text and structured', function (string $mode): void {
        Http::preventStrayRequests();
        Http::fake(['api.mistral.ai/*' => Http::response(chatCompletionOk())]);

        if ($mode === 'structured') {
            Prism::structured()->using(Provider::Mistral, 'mistral-large-latest')->withSchema(cacheSchema())->withPrompt('hi')
                ->withProviderOptions(['prompt_cache_key' => 'tenant-7'])->asStructured();
        } else {
            Prism::text()->using(Provider::Mistral, 'mistral-large-latest')->withPrompt('hi')
                ->withProviderOptions(['prompt_cache_key' => 'tenant-7'])->asText();
        }

        expect(onlyBody()['prompt_cache_key'])->toBe('tenant-7');
    })->with(['text', 'structured']);

    it('sends prompt_cache_key on a stream', function (): void {
        Http::preventStrayRequests();
        Http::fake(['api.mistral.ai/*' => Http::response(
            'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['content' => 'ok'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])."\n\ndata: [DONE]\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        )]);

        foreach (Prism::text()->using(Provider::Mistral, 'mistral-large-latest')->withPrompt('hi')
            ->withProviderOptions(['prompt_cache_key' => 'tenant-7'])->asStream() as $ignored) {
            // Drain.
        }

        expect(onlyBody()['prompt_cache_key'])->toBe('tenant-7');
    });

    it('refuses a key over 64 characters before sending', function (): void {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(chatCompletionOk())]);

        expect(fn () => Prism::text()->using(Provider::Mistral, 'mistral-large-latest')->withPrompt('hi')
            ->withProviderOptions(['prompt_cache_key' => str_repeat('k', 65)])->asText())
            ->toThrow(PrismException::class, 'prompt_cache_key');

        Http::assertNothingSent();
    });
});

it('reads negative or non-numeric Chat Completions usage counts as zero or absent, never as negative', function (): void {
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response(chatCompletionOk([
        'prompt_tokens' => 100,
        'completion_tokens' => -2,
        'prompt_tokens_details' => ['cached_tokens' => -50, 'cache_write_tokens' => 'many'],
    ]))]);

    $usage = Prism::text()->using(Provider::OpenAI, 'gpt-5.5')->withPrompt('hi')->asText()->usage;

    expect($usage->promptTokens)->toBe(100)
        ->and($usage->completionTokens)->toBe(0)
        ->and($usage->cacheReadInputTokens)->toBeNull()
        ->and($usage->cacheWriteInputTokens)->toBeNull();
});
