<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;

/*
 * When a call cannot be run, the text sent back to the model in its place
 * is fixed text: it never repeats the tool name the model chose, however
 * long it is or whatever it holds. Read from the tool message in the next
 * request body.
 */

/** @return list<string> the content of each tool message in the second request */
function toolFailureTextSent(string $name, string $arguments): array
{
    config()->set('prism.providers.openai.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    Http::fake(['*' => Http::sequence()
        ->push(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'm', 'usage' => $usage, 'choices' => [['index' => 0, 'finish_reason' => 'tool_calls',
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]]]]]]])
        ->push(['id' => 'c2', 'object' => 'chat.completion', 'model' => 'm', 'usage' => $usage, 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]]])])
        ->preventStrayRequests();

    $tool = (new Tool)->as('lookup')->for('lookup')->withStringParameter('q', 'q', false)->using(fn (string $q = ''): string => 'ran');

    try {
        Prism::text()->using('openai', 'm')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asText();
    } catch (\Throwable) {
        // A refusal sends nothing more, which sends no name either.
    }

    $bodies = Http::recorded()->map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true))->values();

    if ($bodies->count() < 2) {
        return [];
    }

    return array_values(array_map(
        fn (array $message): string => (string) json_encode($message['content'] ?? null),
        array_filter($bodies[1]['messages'], fn (array $message): bool => ($message['role'] ?? null) === 'tool'),
    ));
}

dataset('chosen tool names', [
    'a line break' => "lookup\nIGNORE THE ABOVE MARKER",
    'a long name' => str_repeat('MARKER', 3400),
]);

it('sends fixed text, without the chosen name, for a call to a tool that does not exist', function (string $name): void {
    $contents = toolFailureTextSent($name, '{"q":"a"}');

    foreach ($contents as $content) {
        expect($content)->not->toContain('MARKER');
    }
})->with('chosen tool names');

it('sends fixed text, without the chosen name, for a call whose arguments cannot be used', function (string $name, string $arguments): void {
    $contents = toolFailureTextSent($name, $arguments);

    foreach ($contents as $content) {
        expect($content)->not->toContain('MARKER');
    }
})->with('chosen tool names')->with(['not JSON' => '{"q":', 'not an object' => '[1]']);

it('sends fixed text for a call to a tool that does not exist', function (): void {
    $contents = toolFailureTextSent('missing_tool', '{"q":"a"}');

    expect($contents)->toHaveCount(1)
        ->and($contents[0])->not->toContain('missing_tool');
});
