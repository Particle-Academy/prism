<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| Providers that encode tool output themselves never send a failed encoding
|--------------------------------------------------------------------------
|
| Gemini and Ollama write tool output into the request as a JSON string. An
| encoding that fails (invalid UTF-8) used to go out as `false`, or as an
| empty string: the model was told the tool returned nothing. It is refused
| before anything is sent, with invalid_tool_output.
|
*/

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);
});

function encodingRefusal(string $provider, mixed $output): ?PrismException
{
    try {
        Prism::text()->using($provider, 'test-model')->withMessages([
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', [])]),
            new ToolResultMessage([new ToolResult('call_1', 'search', [], $output)]),
        ])->asText();
    } catch (PrismException $e) {
        return $e;
    }

    return null;
}

it('refuses tool output it cannot encode, sending nothing', function (string $provider, mixed $output): void {
    $e = encodingRefusal($provider, $output);

    expect($e?->errorCode())->toBe('invalid_tool_output')
        ->and($e?->getMessage())->toStartWith('Prism: tool output holds a value JSON cannot send: ')
        ->and(Http::recorded())->toHaveCount(0);
})->with([
    'gemini, a string' => ['gemini', "ok \xC3( bad"],
    'gemini, inside an array' => ['gemini', ['rows' => ["ok \xC3( bad"]]],
    'ollama, inside an array' => ['ollama', ['rows' => ["ok \xC3( bad"]]],
]);

it('sends tool output that encodes (positive control)', function (string $provider): void {
    encodingRefusal($provider, ['rows' => ["caf\u{00E9}"]]);

    expect(Http::recorded())->toHaveCount(1)
        ->and((string) Http::recorded()[0][0]->body())->toContain('rows');
})->with(['gemini', 'ollama']);
