<?php

declare(strict_types=1);

namespace Tests\ValueObjects;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;

/*
|--------------------------------------------------------------------------
| Argument text is usable only as a JSON object, or as ""
|--------------------------------------------------------------------------
|
| Text whose JSON value is anything but an object is unusable, including
| the text `0`, `null` and `[]`: such a call is flagged, never run, and
| never read as an empty argument set. The empty string is the one text
| that means no arguments were given.
|
*/

dataset('argument text that is not an object', [
    'the text 0' => ['0'],
    'null' => ['null'],
    'null with spaces' => [' null '],
    'an empty list' => ['[]'],
    'an empty list with spaces' => [" [ ]\n"],
]);

it('flags argument text that is not an object as unusable', function (string $text): void {
    $call = new ToolCall('c', 'probe', $text);

    expect($call->hasMalformedArguments())->toBeTrue()
        ->and(fn (): array => $call->arguments())->toThrow(PrismException::class)
        ->and(fn (): \stdClass => $call->argumentsAsObject())->toThrow(PrismException::class)
        ->and($call->toArray()['arguments'])->toBe(']')
        ->and($call->toArray()['arguments_malformed'] ?? null)->toBeTrue();
})->with('argument text that is not an object');

it('keeps the empty string and an empty object usable as no arguments', function (string $text): void {
    $call = new ToolCall('c', 'probe', $text);

    expect($call->hasMalformedArguments())->toBeFalse()
        ->and($call->arguments())->toBe([])
        ->and($call->argumentsAsJson())->toBe('{}');
})->with(['an empty string' => [''], 'an empty object' => ['{}'], 'an empty object with spaces' => [' { } ']]);

it('never runs a tool on argument text that is not an object', function (string $text): void {
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.openai.api_key', 'fake');
    Http::preventStrayRequests();

    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    Http::fake(['*' => Http::sequence()
        ->push(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'probe', 'arguments' => $text]]]], 'finish_reason' => 'tool_calls']], 'usage' => $usage])
        ->push(['id' => 'c2', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => $usage]),
    ]);

    $runs = 0;
    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q', false)->using(function () use (&$runs): string {
        $runs++;

        return 'ran';
    });

    try {
        $response = Prism::text()->using('openai', 'm')->withPrompt('p')->withTools([$tool])->withMaxSteps(3)->asText();
        $call = $response->steps[0]->toolCalls[0];
        expect($call->hasMalformedArguments())->toBeTrue();
    } catch (PrismException) {
        // Refusing the step is as good as reporting the call failed.
    }

    expect($runs)->toBe(0);
})->with('argument text that is not an object');
