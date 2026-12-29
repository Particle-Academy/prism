<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAICompatible;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Media\Image;

/**
 * @param  array<string, mixed>  $message
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function completion(array $message, string $finishReason = 'stop', array $extra = []): array
{
    return [
        'id' => 'chatcmpl-1',
        'model' => 'my-model',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', ...$message], 'finish_reason' => $finishReason]],
        ...$extra,
    ];
}

beforeEach(function (): void {
    config()->set('prism.providers.my-service', [
        'driver' => 'openai-compatible',
        'url' => 'https://example.com/v1',
        'api_key' => 'my-key',
        'headers' => ['X-Team' => 'docs'],
    ]);
});

it('generates text', function (): void {
    Http::fake(['https://example.com/v1/chat/completions' => Http::response(completion(['content' => 'Hello!'], extra: [
        'usage' => [
            'prompt_tokens' => 20,
            'completion_tokens' => 5,
            'prompt_tokens_details' => ['cached_tokens' => 8],
            'completion_tokens_details' => ['reasoning_tokens' => 2],
        ],
    ]))])->preventStrayRequests();

    $response = Prism::text()
        ->using('my-service', 'my-model')
        ->withSystemPrompt('Be brief.')
        ->withPrompt('Hi')
        ->withMaxTokens(100)
        ->withProviderOptions(['seed' => 7, 'model' => 'ignored'])
        ->asText();

    expect($response->text)->toBe('Hello!')
        ->and($response->finishReason)->toBe(FinishReason::Stop)
        ->and($response->usage->promptTokens)->toBe(12)
        ->and($response->usage->cacheReadInputTokens)->toBe(8)
        ->and($response->usage->completionTokens)->toBe(5)
        ->and($response->usage->thoughtTokens)->toBe(2)
        ->and($response->meta->id)->toBe('chatcmpl-1')
        ->and($response->meta->model)->toBe('my-model');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer my-key')
        && $request->hasHeader('X-Team', 'docs')
        && $request->data() === [
            'seed' => 7,
            'model' => 'my-model',
            'messages' => [
                ['role' => 'system', 'content' => 'Be brief.'],
                ['role' => 'user', 'content' => 'Hi'],
            ],
            'max_tokens' => 100,
        ]);
});

it('sends no authorization header without a key', function (): void {
    config()->set('prism.providers.my-service.api_key');
    Http::fake(['*' => Http::response(completion(['content' => 'Hello!']))]);

    Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText();

    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
});

it('accepts a response that leaves optional fields out', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => null]]], 'usage' => null])]);

    $response = Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText();

    expect($response->text)->toBe('')
        ->and($response->finishReason)->toBe(FinishReason::Unknown)
        ->and($response->usage->promptTokens)->toBe(0)
        ->and($response->meta->model)->toBe('my-model');
});

it('calls tools and sends their results back', function (string $finishReason, ?string $id): void {
    Http::fakeSequence('https://example.com/v1/chat/completions')
        ->push(completion(['content' => null, 'tool_calls' => [
            ['id' => $id, 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Detroit"}']],
            ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'time', 'arguments' => '{}']],
        ]], $finishReason))
        ->push(completion(['content' => 'It is sunny.']));

    $response = Prism::text()
        ->using('my-service', 'my-model')
        ->withTools([
            Tool::as('weather')->for('Get the weather')->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
            Tool::as('time')->for('Get the time')->using(fn (): string => '15:00'),
        ])
        ->withToolChoice(ToolChoice::Any)
        ->withMaxSteps(3)
        ->withPrompt('Do I need a coat?')
        ->asText();

    expect($response->text)->toBe('It is sunny.')
        ->and($response->steps)->toHaveCount(2)
        ->and($response->steps[0]->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->steps[0]->toolResults[0]->result)->toBe('Sunny in Detroit');

    [$first, $second] = Http::recorded()->map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true))->all();
    $rawFirst = Http::recorded()[0][0]->body();

    expect($first['tool_choice'])->toBe('required')
        ->and($first['tools'][0]['function']['parameters']['required'])->toBe(['city'])
        ->and($rawFirst)->toContain('"parameters":{"type":"object","properties":{},"required":[]}')
        ->and($second['tool_choice'])->toBe('auto');

    [, $assistant, $weather, $time] = $second['messages'];

    expect($assistant['tool_calls'][0]['function'])->toBe(['name' => 'weather', 'arguments' => '{"city":"Detroit"}'])
        ->and($assistant['tool_calls'][1]['function']['arguments'])->toBe('{}')
        ->and($assistant['tool_calls'][0]['id'])->not->toBeEmpty()
        ->and($weather)->toBe(['role' => 'tool', 'tool_call_id' => $assistant['tool_calls'][0]['id'], 'content' => 'Sunny in Detroit'])
        ->and($time)->toBe(['role' => 'tool', 'tool_call_id' => 'call_2', 'content' => '15:00']);
})->with([
    'finish reason tool_calls' => ['tool_calls', 'call_1'],
    'finish reason stop' => ['stop', 'call_1'],
    'no id' => ['tool_calls', null],
]);

it('joins the text of a list of parts', function (): void {
    Http::fake(['*' => Http::response(completion(['content' => [
        ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'Hm.']]],
        ['type' => 'text', 'text' => 'Hello'],
        ['type' => 'text', 'text' => ' there!'],
    ]]))]);

    expect(Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText()->text)->toBe('Hello there!');
});

it('sends the text of a list of parts back as a string', function (): void {
    Http::fakeSequence('https://example.com/v1/chat/completions')
        ->push(completion(['content' => [['type' => 'text', 'text' => 'Let me look.']], 'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'time', 'arguments' => '{}']],
        ]], 'tool_calls'))
        ->push(completion(['content' => 'It is 15:00.']));

    Prism::text()
        ->using('my-service', 'my-model')
        ->withTools([Tool::as('time')->for('Get the time')->using(fn (): string => '15:00')])
        ->withMaxSteps(2)
        ->withPrompt('What time is it?')
        ->asText();

    expect(Http::recorded()[1][0]->data()['messages'][1]['content'])->toBe('Let me look.');
});

it('lets the model try again when the arguments of a tool call are not a JSON object', function (mixed $arguments, string $raw): void {
    Http::fakeSequence('https://example.com/v1/chat/completions')
        ->push(completion(['content' => null, 'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => $arguments]],
        ]], 'tool_calls'))
        ->push(completion(['content' => 'Which city?']));

    $calls = 0;
    $response = Prism::text()
        ->using('my-service', 'my-model')
        ->withTools([Tool::as('weather')->for('Get the weather')->withStringParameter('city', 'The city')
            ->using(function (string $city) use (&$calls): string {
                $calls++;

                return 'Sunny';
            })])
        ->withMaxSteps(2)
        ->withPrompt('Do I need a coat?')
        ->asText();

    expect($response->text)->toBe('Which city?')
        ->and($calls)->toBe(0);

    [, $assistant, $result] = Http::recorded()[1][0]->data()['messages'];

    expect($assistant['tool_calls'][0]['function']['arguments'])->toBe(json_encode(['raw' => $raw]))
        ->and($result['tool_call_id'])->toBe('call_1')
        ->and($result['content'])->toContain('Parameter validation error');
})->with([
    'cut off' => ['{"city":', '{"city":'],
    'plain text' => ['Detroit', 'Detroit'],
    'a string' => ['"Detroit"', '"Detroit"'],
    'a list' => ['["Detroit"]', '["Detroit"]'],
    'a decoded list' => [['Detroit'], '["Detroit"]'],
]);

it('reads the arguments of a tool call in every form', function (mixed $arguments, array $expected, string $sent): void {
    Http::fakeSequence('https://example.com/v1/chat/completions')
        ->push(completion(['content' => null, 'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => $arguments]],
        ]], 'tool_calls'))
        ->push(completion(['content' => 'Sunny.']));

    $received = null;
    Prism::text()
        ->using('my-service', 'my-model')
        ->withTools([Tool::as('weather')->for('Get the weather')
            ->using(function (...$arguments) use (&$received): string {
                $received = $arguments;

                return 'Sunny';
            })])
        ->withMaxSteps(2)
        ->withPrompt('Do I need a coat?')
        ->asText();

    expect($received)->toBe($expected)
        ->and(Http::recorded()[1][0]->data()['messages'][1]['tool_calls'][0]['function']['arguments'])->toBe($sent);
})->with([
    'a decoded object' => [['city' => 'Detroit'], ['city' => 'Detroit'], '{"city":"Detroit"}'],
    'encoded twice' => ['"{\"city\":\"Detroit\"}"', ['city' => 'Detroit'], '{"city":"Detroit"}'],
    'a line break in a string' => ["{\"city\":\"De\ntroit\"}", ['city' => "De\ntroit"], '{"city":"De\ntroit"}'],
    'null' => [null, [], '{}'],
    'empty' => ['', [], '{}'],
    'an empty list' => ['[]', [], '{}'],
]);

it('does not run a tool call that was cut off', function (): void {
    Http::fake(['*' => Http::response(completion(['content' => null, 'tool_calls' => [
        ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":"Det']],
    ]], 'length'))]);

    $response = Prism::text()
        ->using('my-service', 'my-model')
        ->withTools([Tool::as('weather')->for('Get the weather')->withStringParameter('city', 'The city')
            ->using(fn (string $city): string => throw new \Exception('must not run'))])
        ->withMaxSteps(3)
        ->withPrompt('Do I need a coat?')
        ->asText();

    expect($response->finishReason)->toBe(FinishReason::Length)
        ->and($response->toolResults)->toBe([]);
});

it('sends images', function (): void {
    Http::fake(['*' => Http::response(completion(['content' => 'A diamond']))]);

    Prism::text()
        ->using('my-service', 'my-model')
        ->withPrompt('What is this?', [Image::fromUrl('https://example.com/a.png'), Image::fromBase64('YWJj', 'image/png')])
        ->asText();

    Http::assertSent(fn (Request $request): bool => $request->data()['messages'][0]['content'] === [
        ['type' => 'text', 'text' => 'What is this?'],
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a.png']],
        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,YWJj']],
    ]);
});

it('reads the error message of different services', function (array $body, string $message): void {
    Http::fake(['*' => Http::response($body, 400)]);

    expect(fn () => Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText())
        ->toThrow(PrismException::class, $message);
})->with([
    'openai' => [['error' => ['type' => 'invalid_request', 'message' => 'Bad model']], 'my-service Error [400]: invalid_request - Bad model'],
    'a plain error' => [['error' => 'Bad model'], 'my-service Error [400]: Bad model'],
    'a message' => [['message' => 'Bad model'], 'my-service Error [400]: Bad model'],
    'a detail' => [['detail' => 'Bad model'], 'my-service Error [400]: Bad model'],
    'something else' => [['detail' => [['msg' => 'Bad model']]], 'my-service Error [400]: Unknown error'],
]);

it('throws on an error that came with status 200', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'No capacity']])]);

    Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText();
})->throws(PrismException::class, 'my-service Error: No capacity');

it('throws a rate limit exception on 429', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'Slow down']], 429)]);

    Prism::text()->using('my-service', 'my-model')->withPrompt('Hi')->asText();
})->throws(PrismRateLimitedException::class);
