<?php

declare(strict_types=1);

namespace Tests\Providers\Requesty;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

beforeEach(function (): void {
    config()->set('prism.providers.requesty.api_key', 'k');
});

it('throws the error Requesty sends in the body of a 200 response', function (array $body, string $message): void {
    Http::fake(fn () => Http::response($body))->preventStrayRequests();

    expect(fn () => Prism::structured()
        ->using('requesty', 'openai/gpt-4o')
        ->withSchema(new ObjectSchema('output', 'o', [new StringSchema('data', 'd')], ['data']))
        ->withPrompt('Give me some data')
        ->asStructured()
    )->toThrow(PrismException::class, $message);

    Http::assertSentCount(1);
})->with([
    'an error of Requesty' => [['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 'Requesty Error [429]: Rate limit exceeded'],
    'an error of the provider' => [['error' => ['code' => 502, 'message' => 'The server had an error', 'metadata' => ['provider_name' => 'Azure']]], 'Requesty Provider Error (Azure): The server had an error'],
    'flagged input' => [['error' => ['code' => 403, 'message' => 'Flagged', 'metadata' => ['reasons' => ['violence'], 'flagged_input' => 'text']]], 'Requesty Moderation Error: Flagged. Flagged input: text'],
    'an empty body' => [[], 'Requesty Error: Empty response'],
]);

it('throws when a structured reply ends with tool calls and holds none', function (?string $content, int $maxSteps): void {
    Http::fake(fn () => Http::response(['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]));

    expect(fn () => Prism::structured()->using('requesty', 'm')->withTools([Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => 'PAID')])->withMaxSteps($maxSteps)
        ->withSchema(new ObjectSchema('reply', 'r', [new StringSchema('answer', 'a')], ['answer']))->withPrompt('GO')->asStructured()
    )->toThrow(PrismException::class, 'Requesty: the reply ended as "tool_calls" but holds no function call.');

    Http::assertSentCount(1);
})->with(['a document' => ['{"answer":"DONE"}'], 'another text' => ['hello'], 'no text' => [null]])->with(['one step' => [1], 'three steps' => [3]]);
