<?php

declare(strict_types=1);

namespace Tests\Providers\Azure;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

it('throws the error Azure sends in the body of a 200 response', function (mixed $body, string $message): void {
    config()->set('prism.providers.azure.api_key', 'k');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    Http::fake(fn () => Http::response($body))->preventStrayRequests();

    expect(fn () => Prism::structured()
        ->using('azure', 'm')
        ->withSchema(new ObjectSchema('output', 'o', [new StringSchema('data', 'd')], ['data']))
        ->withPrompt('Give me some data')
        ->asStructured()
    )->toThrow(PrismException::class, $message);

    Http::assertSentCount(1);
})->with([
    'an error' => [['error' => ['code' => '429', 'message' => 'Rate limit exceeded']], 'Azure Error: Rate limit exceeded'],
    'an error beside an answer' => [['error' => ['message' => 'Server error'], 'choices' => [['message' => ['role' => 'assistant', 'content' => '{"data":"x"}'], 'finish_reason' => 'stop']]], 'Azure Error: Server error'],
    'an empty body' => [[], 'Azure Error: Empty response'],
]);
