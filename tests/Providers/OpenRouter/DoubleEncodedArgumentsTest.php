<?php

declare(strict_types=1);

namespace Tests\Providers\OpenRouter;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\OpenRouter\Maps\ToolCallMap;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

beforeEach(function (): void {
    config()->set('prism.providers.openrouter.api_key', 'sk-or-1234');
});

/** The cities the tool ran for, when the model sends one call with these arguments. */
function openRouterCitiesFor(string $mode, mixed $arguments): array
{
    $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => $arguments]];
    $reply = fn (array $message, string $finishReason): array => [
        'id' => 'gen-1',
        'model' => 'openai/gpt-4-turbo',
        'choices' => [['index' => 0, 'finish_reason' => $finishReason, $mode === 'stream' ? 'delta' : 'message' => ['role' => 'assistant', ...$message]]],
    ];
    $first = $reply(['content' => null, 'tool_calls' => [$mode === 'stream' ? ['index' => 0, ...$call] : $call]], 'tool_calls');
    $second = $reply(['content' => '{"answer":"Sunny"}'], 'stop');

    $sequence = Http::sequence();
    foreach ([$first, $second] as $response) {
        $mode === 'stream'
            ? $sequence->push('data: '.json_encode($response)."\n\ndata: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream'])
            : $sequence->push($response);
    }
    Http::fake(['*' => $sequence])->preventStrayRequests();

    $cities = [];
    $tool = Tool::as('weather')
        ->for('Get the weather')
        ->withStringParameter('city', 'The city')
        ->using(function (string $city) use (&$cities): string {
            $cities[] = $city;

            return 'Sunny';
        });

    if ($mode === 'structured') {
        Prism::structured()
            ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
            ->withSchema(new ObjectSchema('output', 'The output', [new StringSchema('answer', 'The answer')], ['answer']))
            ->withPrompt('What is the weather?')
            ->withTools([$tool])
            ->withMaxSteps(2)
            ->asStructured();

        return $cities;
    }

    $request = Prism::text()
        ->using(Provider::OpenRouter, 'openai/gpt-4-turbo')
        ->withPrompt('What is the weather?')
        ->withTools([$tool])
        ->withMaxSteps(2);

    $mode === 'stream' ? iterator_to_array($request->asStream(), false) : $request->asText();

    return $cities;
}

it('runs the tool with the decoded arguments', function (string $mode, string $arguments, string $city): void {
    expect(openRouterCitiesFor($mode, $arguments))->toBe([$city]);

    // The model gets back the object it meant, not the string around it.
    $assistant = collect(Http::recorded()[1][0]->data()['messages'])->firstWhere('role', 'assistant');
    expect(json_decode((string) $assistant['tool_calls'][0]['function']['arguments'], true))->toBe(['city' => $city]);
})->with(['text', 'structured', 'stream'])->with([
    'a JSON object' => ['{"city":"Detroit"}', 'Detroit'],
    'a double-encoded JSON object' => [json_encode('{"city":"Detroit"}'), 'Detroit'],
]);

it('accepts arguments that are already an object', function (string $mode): void {
    expect(openRouterCitiesFor($mode, ['city' => 'Detroit']))->toBe(['Detroit']);
})->with(['text', 'structured']);

it('still refuses text that holds no JSON object', function (string $arguments): void {
    $toolCall = ToolCallMap::map([['id' => 'call_1', 'function' => ['name' => 'weather', 'arguments' => $arguments]]])[0];

    expect($toolCall->hasMalformedArguments())->toBeTrue();
})->with([
    'a string' => ['"Detroit"'],
    'a double-encoded list' => ['"[1]"'],
    'a double-encoded number' => ['"42"'],
    'an object encoded three times' => [json_encode(json_encode('{"city":"Detroit"}'))],
    'truncated JSON' => ['{"city":'],
]);
