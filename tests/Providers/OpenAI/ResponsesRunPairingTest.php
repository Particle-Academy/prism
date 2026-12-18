<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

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
| OpenAI Responses: which call a result answers
|--------------------------------------------------------------------------
|
| Calls with no output between them are one run. A result answers a tool
| call of the run by its call id; a stored item that holds no call only
| shares the id, and neither answers the result nor lends the call id a
| result must carry. An empty id is no id. Where calls share a call id, a
| result found by it must name one of those calls.
|
*/

/** @return array{0: ?list<array<string, mixed>>, 1: ?PrismException} */
function runSend(array $messages): array
{
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-5',
        'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'ok']]]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
    ])]);

    $error = null;

    try {
        Prism::text()->using('openai', 'gpt-5')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    $recorded = Http::recorded();

    return [$recorded->isEmpty() ? null : json_decode((string) $recorded->first()[0]->body(), true)['input'], $error];
}

/** @return list<array<string, mixed>> */
function runItems(array $input, string $type): array
{
    return array_values(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === $type));
}

it('answers no call with a result whose id is empty', function (): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'f', '{bad', 'call_a')]),
        new ToolResultMessage([new ToolResult('', 'f', [], 'failed', 'b')]),
        new UserMessage('again'),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('malformed_tool_call_arguments');
});

it('sends the stored record of a call with an empty item id without one', function (): void {
    $item = ['type' => 'function_call', 'id' => '', 'call_id' => 'c', 'name' => 'g', 'arguments' => '{bad'];

    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'g', '{bad', 'c')], ['output_items' => [$item]]),
        new ToolResultMessage([new ToolResult('', 'g', [], 'failed', 'c')]),
        new UserMessage('again'),
    ]);

    expect($error)->toBeNull()
        ->and(runItems($input, 'function_call'))->toBe([['type' => 'function_call', 'call_id' => 'c', 'name' => 'g', 'arguments' => '{}']]);
});

it('answers a later tool call of the run before an earlier stored item that holds no call', function (): void {
    $decoy = ['type' => 'function_call', 'id' => 'c', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{"d":1}'];

    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_b', 'f', ['q' => 1])], ['output_items' => [$decoy]]),
        new AssistantMessage('', [new ToolCall('c', 'f', ['q' => 2])]),
        new ToolResultMessage([new ToolResult('fc_b', 'f', [], 'first'), new ToolResult('c', 'f', ['q' => 2], 'second'), new ToolResult('', 'f', [], 'third', 'call_a')]),
        new UserMessage('again'),
    ]);

    expect($error)->toBeNull();

    $byArguments = array_column(runItems($input, 'function_call'), 'call_id', 'arguments');
    $outputs = array_column(runItems($input, 'function_call_output'), 'call_id', 'output');

    expect($outputs['second'])->toBe($byArguments['{"q":2}'])
        ->and($outputs['second'])->not->toBe('call_a');
});

it('refuses a result found by a shared call id that names another of its calls', function (): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('a', 'g', ['q' => 1], 'b'), new ToolCall('x', 'g', ['q' => 2], 'b')]),
        new ToolResultMessage([new ToolResult('x', 'g', [], 'for x', 'b'), new ToolResult('a', 'g', [], 'for a', 'b')]),
        new UserMessage('again'),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('duplicate_tool_call_id');
});

it('lends no call id from a stored item that holds no call', function (): void {
    $decoy = ['type' => 'function_call', 'id' => 'b', 'call_id' => 'a', 'name' => 'f', 'arguments' => '{"d":1}'];

    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('b', 'f', ['q' => 1], 'c')], ['output_items' => [$decoy]]),
        new ToolResultMessage([new ToolResult('b', 'f', ['q' => 1], 'ok', 'a')]),
        new UserMessage('again'),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('unresolved_tool_result');
});

/*
 * A call received without an item id, and its result recorded without one,
 * pair by call_id. One that repeats, in a later turn or in the same step, is
 * sent renamed, each output under its own call's call_id.
 */
it('sends calls without item ids whose call_id repeats, renamed', function (bool $sameStep): void {
    $call = fn (int $q): ToolCall => new ToolCall('', 'f', ['q' => $q], 'call_x');
    $result = fn (int $q, string $output): ToolResult => new ToolResult('', 'f', ['q' => $q], $output, 'call_x');

    $messages = $sameStep
        ? [
            new UserMessage('go'),
            new AssistantMessage('', [$call(1), $call(2)]),
            new ToolResultMessage([$result(1, 'one'), $result(2, 'two')]),
            new UserMessage('again'),
        ]
        : [
            new UserMessage('go'),
            new AssistantMessage('', [$call(1)]),
            new ToolResultMessage([$result(1, 'one')]),
            new AssistantMessage('', [$call(2)]),
            new ToolResultMessage([$result(2, 'two')]),
            new UserMessage('again'),
        ];

    [$input, $error] = runSend($messages);

    expect($error)->toBeNull();

    $byArguments = array_column(runItems($input, 'function_call'), 'call_id', 'arguments');
    $outputs = array_column(runItems($input, 'function_call_output'), 'call_id', 'output');

    expect($byArguments)->toHaveCount(2)
        ->and($byArguments['{"q":1}'])->not->toBe($byArguments['{"q":2}'])
        ->and($outputs['one'])->toBe($byArguments['{"q":1}'])
        ->and($outputs['two'])->toBe($byArguments['{"q":2}']);
})->with(['across turns' => [false], 'within a step' => [true]]);

/*
 * A result that reaches a lone call only by its call_id (its own id names no
 * call, or is empty) answers that call if it names the call's tool. Its
 * arguments are never compared with the call's.
 */
dataset('a result id naming no call', ['an id naming no call' => ['ghost'], 'an empty id' => ['']]);

it('sends a lone call\'s result reached by call_id whatever arguments it states', function (string $id): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_a', 'f', ['q' => '1'], 'call_a')]),
        new ToolResultMessage([new ToolResult($id, 'f', ['q' => '2'], 'r', 'call_a')]),
        new UserMessage('again'),
    ]);

    expect($error)->toBeNull()
        ->and(array_column(runItems($input, 'function_call_output'), 'call_id', 'output'))->toBe(['r' => 'call_a']);
})->with('a result id naming no call');

it('refuses a lone call\'s result reached by call_id that names another tool', function (string $id): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_a', 'delete', ['q' => '1'], 'call_a')]),
        new ToolResultMessage([new ToolResult($id, 'lookup', [], 'r', 'call_a')]),
        new UserMessage('again'),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('duplicate_tool_call_id');
})->with('a result id naming no call');

// Two calls under one call_id answered by one result: the second call has no
// answer, and nothing says which of the two the one result answers.
it('refuses two host-built calls sharing a call_id answered by one result', function (bool $followed): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('', 'f', ['q' => 1], 'call_a'), new ToolCall('', 'f', ['q' => 2], 'call_a')]),
        new ToolResultMessage([new ToolResult('', 'f', [], 'only', 'call_a')]),
        ...($followed ? [new UserMessage('again')] : []),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('duplicate_tool_call_id');
})->with(['followed by a user turn' => [true], 'as the last message' => [false]]);

/*
 * A result placed by its call_id alone, where several calls share that
 * call_id, leaves the others unanswered: every call sharing it must be
 * answered.
 */
it('refuses fewer results than the calls sharing the call_id they are placed by', function (array $calls, string $resultId): void {
    [$input, $error] = runSend([
        new UserMessage('go'),
        new AssistantMessage('', array_map(fn (string $id): ToolCall => new ToolCall($id, 'f', ['q' => $id], 'call_a'), $calls)),
        new ToolResultMessage([new ToolResult($resultId, 'f', [], 'only', 'call_a')]),
        new UserMessage('again'),
    ]);

    expect($input)->toBeNull()
        ->and($error?->code())->toBe('duplicate_tool_call_id');
})->with([
    'item ids fc_1 and fc_2, an empty result id' => [['fc_1', 'fc_2'], ''],
    'item ids fc_1 and fc_2, the result id the call_id' => [['fc_1', 'fc_2'], 'call_a'],
    'item ids "" then x, an empty result id' => [['', 'x'], ''],
    'item ids x then "", an empty result id' => [['x', ''], ''],
]);
