<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

/*
 * A stream is refused when a piece of a tool call does not belong to exactly
 * one call. The tokens the stream had reported by then are on the exception.
 */

it('reports the usage so far when a piece of a call is refused', function (string $provider, string $url = ''): void {
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $url === '' ?: config()->set("prism.providers.{$provider}.url", $url);
    $usage = ['prompt_tokens' => 11, 'completion_tokens' => 3, 'input_tokens' => 11, 'output_tokens' => 3, 'total_tokens' => 14];
    $chunk = function (array $call) use ($provider, $usage): string {
        $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => 0, 'type' => 'function', ...$call]]];

        return 'data: '.json_encode($provider === 'qwen'
            ? ['output' => ['choices' => [['message' => $message, 'finish_reason' => 'null']]], 'usage' => $usage, 'request_id' => 'r']
            : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $message, 'finish_reason' => null]], 'usage' => $usage])."\n\n";
    };
    Http::fake(['*' => Http::response(
        $chunk(['id' => null, 'function' => ['name' => 'pay', 'arguments' => '{}']]).$chunk(['id' => 'LateID123', 'function' => ['arguments' => '']]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )])->preventStrayRequests();
    $ran = 0;
    $thrown = null;

    try {
        iterator_to_array(Prism::text()->using($provider, 'm')->withPrompt('go')->withMaxSteps(2)->withTools([
            Tool::as('pay')->for('t')->using(function () use (&$ran): string {
                $ran++;

                return 'PAID';
            }),
        ])->asStream(), false);
    } catch (PrismStreamDecodeException $e) {
        $thrown = $e;
    }

    $reported = $thrown?->streamFailureUsage();

    // Requesty reports the usage of each chunk, every other one the usage so far.
    $times = $provider === 'requesty' ? 2 : 1;

    expect($thrown)->not->toBeNull()
        ->and($reported?->usage->promptTokens)->toBe(11 * $times)
        ->and($reported?->usage->completionTokens)->toBe(3 * $times)
        ->and($reported?->stepIndex)->toBe(0)
        ->and($ran)->toBe(0);
    Http::assertSentCount(1);
})->with([
    'mistral' => ['mistral'],
    'openai chat completions' => ['openai'],
    'azure' => ['azure', 'https://test-resource.openai.azure.com'],
    'deepseek' => ['deepseek'],
    'groq' => ['groq'],
    'openrouter' => ['openrouter'],
    'qwen' => ['qwen'],
    'requesty' => ['requesty'],
    'xai' => ['xai'],
    'z' => ['z', 'https://z.example.test'],
]);
