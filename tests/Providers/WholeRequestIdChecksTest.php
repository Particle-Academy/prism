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
| Id checks that read the whole request
|--------------------------------------------------------------------------
|
| An empty id is no id, on a call or on a result, wherever it is in the
| request: refused before any step is paired. On OpenAI Responses a call or
| result with an empty id is named by its result id when it has one.
|
| Where an id repeats anywhere in the request, in another step too, a
| result's name and arguments are compared with the call it pairs with; a
| result stating no arguments claims none.
|
*/

/** @return array{0: ?string, 1: int} the refusal code and how many requests were sent */
function wholeRequestSend(string $route, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.mistral.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', $route === 'openai-chat' ? 'chat_completions' : 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);

    [$provider, $model] = match ($route) {
        'anthropic' => ['anthropic', 'claude-sonnet-5-5'],
        'mistral' => ['mistral', 'mistral-large-latest'],
        default => ['openai', 'gpt-test'],
    };

    $code = null;

    try {
        Prism::text()->using($provider, $model)->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $code = $e->code() ?? 'uncoded';
    } catch (\Throwable) {
    }

    return [$code, count(Http::recorded())];
}

dataset('every route', ['anthropic', 'openai-chat', 'mistral', 'openai-responses']);

it('refuses an empty id on a call or a result alone', function (string $route, string $kind): void {
    $messages = $kind === 'call'
        ? [new UserMessage('go'), new AssistantMessage('', [new ToolCall('', 'probe', [])])]
        : [new UserMessage('go'), new ToolResultMessage([new ToolResult('', 'probe', [], 'ok', $route === 'openai-responses' ? '' : null)])];

    expect(wholeRequestSend($route, $messages))->toBe(['invalid_tool_call_id', 0]);
})->with('every route')->with(['call', 'result']);

it('refuses a later step\'s empty id before an earlier step is paired', function (string $route, array $later, array $refusingRoutes): void {
    [$callId, $callResultId, $resultId, $resultResultId] = $later;

    $messages = [
        new UserMessage('q'),
        new AssistantMessage('', [
            new ToolCall('call_0', 'g', ['q' => '0.0.0']),
            new ToolCall('call_0', 'f', ['q' => '0.0.1']),
            new ToolCall('call_0', 'g', ['q' => '0.0.2']),
        ]),
        new ToolResultMessage([
            new ToolResult('call_0', 'g', ['q' => '0.0.2'], 'res 0.0.2'),
            new ToolResult('call_0', 'f', ['q' => '0.0.1'], 'res 0.0.1'),
            new ToolResult('call_0', 'g', ['q' => '0.0.0'], 'res 0.0.0'),
        ]),
        new UserMessage('q0'),
        new AssistantMessage('', [new ToolCall($callId, 'f', ['q' => '0.1.0'], $callResultId)]),
        new ToolResultMessage([new ToolResult($resultId, 'f', ['q' => '0.1.0'], 'res 0.1.0', $resultResultId)]),
        new UserMessage('q1'),
    ];

    [$code] = wholeRequestSend($route, $messages);

    if (in_array($route, $refusingRoutes, true)) {
        expect($code)->toBe('invalid_tool_call_id');
    } else {
        expect($code)->not->toBe('invalid_tool_call_id');
    }
})->with('every route')->with([
    'both empty' => [['', null, '', null], ['anthropic', 'openai-chat', 'mistral', 'openai-responses']],
    'call empty' => [['', null, 'x', null], ['anthropic', 'openai-chat', 'mistral', 'openai-responses']],
    'result empty' => [['x', null, '', null], ['anthropic', 'openai-chat', 'mistral', 'openai-responses']],
    'both empty with a result id' => [['', 'c', '', 'c'], ['anthropic', 'openai-chat', 'mistral']],
]);

it('refuses a result contradicting its call where the id repeats in another step', function (string $route, array $args, string $name): void {
    $rid = $route === 'openai-responses' ? 'c1' : null;

    expect(wholeRequestSend($route, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'a'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', 'probe', ['q' => 'a'], 'ok a', $rid)]),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'b'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', $name, $args, 'again', $rid)]),
        new UserMessage('again'),
    ]))->toBe(['duplicate_tool_call_id', 0]);
})->with('every route')->with([
    'other arguments' => [['q' => 'a'], 'probe'],
    'other name' => [[], 'other'],
]);

it('sends a result claiming no arguments where the id repeats in another step', function (string $route): void {
    $rid = $route === 'openai-responses' ? 'c1' : null;

    [$code, $sent] = wholeRequestSend($route, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'a'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', 'probe', ['q' => 'a'], 'ok a', $rid)]),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'b'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', 'probe', [], 'again', $rid)]),
        new UserMessage('again'),
    ]);

    // Sent: the fake provider then fails uncoded.
    expect([$code, $sent])->toBe(['uncoded', 1]);
})->with('every route');

// A call whose arguments cannot be read makes no claim a result stating no
// arguments could contradict; one stating some contradicts it.
it('compares a result with a call of unreadable arguments only where the result states some', function (string $route, array $args, ?string $expected): void {
    $rid = fn (string $r): ?string => $route === 'openai-responses' ? $r : null;

    [$code, $sent] = wholeRequestSend($route, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'probe', '{bad', $rid('c1')), new ToolCall('c1', 'probe', ['q' => 'b'], $rid('c1'))]),
        new ToolResultMessage([
            new ToolResult('c1', 'probe', $args, 'failed', $rid('c1')),
            new ToolResult('c1', 'probe', ['q' => 'b'], 'ok', $rid('c1')),
        ]),
        new UserMessage('again'),
    ]);

    // Sent where nothing is refused: the fake provider then fails uncoded.
    expect($expected === null ? [$code, $sent] : $code)->toBe($expected ?? ['uncoded', 1]);
})->with('every route')->with([
    'no arguments' => [[], null],
    'arguments' => [['q' => 'z'], 'duplicate_tool_call_id'],
]);

/*
 * A stored block or item that holds no call counts where an id repeats, by
 * its id (on Responses, its call_id), and a result it takes is compared with
 * its stored name and arguments.
 */
it('compares results wherever a stored entry holding no call repeats an id', function (string $case): void {
    $stored = ['content_blocks' => [['type' => 'tool_use', 'id' => 'c1', 'name' => 'p', 'input' => ['q' => 'a']]]];
    $item = ['output_items' => [['type' => 'function_call', 'id' => 'fc_s', 'call_id' => 'call_x', 'name' => 'p', 'arguments' => '{"q":"a"}']]];

    $messages = match ($case) {
        'S1 later step states the stored arguments' => ['anthropic', [
            new UserMessage('go'), new AssistantMessage('', [], $stored), new ToolResultMessage([new ToolResult('c1', 'p', [], 'x')]),
            new AssistantMessage('', [new ToolCall('c1', 'p', ['q' => 'b'])]), new ToolResultMessage([new ToolResult('c1', 'p', ['q' => 'a'], 'y')]), new UserMessage('z'),
        ]],
        'S1c stored entry\'s result states the later call\'s arguments' => ['anthropic', [
            new UserMessage('go'), new AssistantMessage('', [], $stored), new ToolResultMessage([new ToolResult('c1', 'p', ['q' => 'b'], 'x')]),
            new AssistantMessage('', [new ToolCall('c1', 'p', ['q' => 'b'])]), new ToolResultMessage([new ToolResult('c1', 'p', [], 'y')]), new UserMessage('z'),
        ]],
        'R10 stored item, later call under its call_id' => ['openai-responses', [
            new UserMessage('go'), new AssistantMessage('', [], $item), new ToolResultMessage([new ToolResult('fc_s', 'p', [], 'x', 'call_x')]),
            new AssistantMessage('', [new ToolCall('fc_2', 'p', ['q' => 'b'], 'call_x')]), new ToolResultMessage([new ToolResult('fc_2', 'p', ['q' => 'a'], 'y', 'call_x')]), new UserMessage('z'),
        ]],
    };

    expect(wholeRequestSend(...$messages))->toBe(['duplicate_tool_call_id', 0]);
})->with([
    'S1 later step states the stored arguments',
    'S1c stored entry\'s result states the later call\'s arguments',
    'R10 stored item, later call under its call_id',
]);

it('sends results stating their own entry\'s arguments where a stored entry repeats an id', function (): void {
    expect(wholeRequestSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [], ['content_blocks' => [['type' => 'tool_use', 'id' => 'c1', 'name' => 'p', 'input' => ['q' => 'a']]]]),
        new ToolResultMessage([new ToolResult('c1', 'p', ['q' => 'a'], 'x')]),
        new AssistantMessage('', [new ToolCall('c1', 'p', ['q' => 'b'])]),
        new ToolResultMessage([new ToolResult('c1', 'p', ['q' => 'b'], 'y')]),
        new UserMessage('z'),
    ]))->toBe(['uncoded', 1]);
});

// Only arguments that are a mapping make a claim: a list states nothing to
// compare. (Arguments as text cannot be held by a tool result here.)
it('sends a result whose arguments are a list where the id repeats', function (string $route): void {
    $rid = $route === 'openai-responses' ? 'c1' : null;

    expect(wholeRequestSend($route, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'a'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', 'probe', ['q'], 'ok a', $rid)]),
        new AssistantMessage('', [new ToolCall('c1', 'probe', ['q' => 'b'], $rid)]),
        new ToolResultMessage([new ToolResult('c1', 'probe', ['q'], 'again', $rid)]),
        new UserMessage('again'),
    ]))->toBe(['uncoded', 1]);
})->with('every route');
