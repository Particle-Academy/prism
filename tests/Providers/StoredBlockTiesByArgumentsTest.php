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
| A stored block ties to its call by id and arguments
|--------------------------------------------------------------------------
|
| Arguments that cannot be read are not arguments. A call holding them is
| tied only by the provider's own record of it: the same id, stored tool
| name and identical raw text. An empty placeholder, another name or other
| text never ties; the call is then appended after the stored content and
| refused for its arguments, so a stored block can never lend one call's
| name to another call's result.
|
| A server tool's stored result answers its call by tool_use_id; one with
| no usable tool_use_id is refused like a client result with none.
|
*/

/** @return array{0: bool, 1: ?PrismException} whether a request was sent, and the refusal */
function tieSend(string $provider, array $messages): array
{
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);

    $error = null;

    try {
        Prism::text()->using($provider, $provider === 'anthropic' ? 'claude-opus-5-5' : 'gpt-5')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    } catch (\Throwable) {
    }

    return [Http::recorded()->isNotEmpty(), $error];
}

/** @return list<ToolCall> two calls share call_b; the first one's arguments cannot be read */
function tieCalls(bool $malformed = true): array
{
    return [
        new ToolCall('call_b', 'g', $malformed ? '{bad' : ['q' => '0.1.0']),
        new ToolCall('call_a', 'f', ['x' => 1]),
        new ToolCall('call_b', 'g', ['q' => '0.2.0']),
    ];
}

function tieResults(): ToolResultMessage
{
    return new ToolResultMessage([
        new ToolResult('call_b', 'g', [], 'g first'),
        new ToolResult('call_a', 'f', ['x' => 1], 'f'),
        new ToolResult('call_b', 'g', ['q' => '0.2.0'], 'g second'),
    ]);
}

it('never ties a stored tool_use with unreadable input to a call with unreadable arguments (Anthropic)', function (): void {
    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', tieCalls(), ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'call_b', 'name' => 'f', 'input' => '{bad'],
        ]]),
        tieResults(),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('malformed_tool_call_arguments');
});

it('never ties a stored function_call with unreadable arguments to a call with unreadable arguments (Responses)', function (): void {
    [$sent, $error] = tieSend('openai', [
        new UserMessage('go'),
        new AssistantMessage('', tieCalls(), ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_b', 'name' => 'f', 'arguments' => '{bad'],
        ]]),
        tieResults(),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('malformed_tool_call_arguments');
});

it('refuses a stored tool_use with unreadable input even where a call has its id (Anthropic)', function (): void {
    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', tieCalls(false), ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'call_b', 'name' => 'f', 'input' => '{bad'],
        ]]),
        tieResults(),
    ]);

    expect($sent)->toBeFalse()
        ->and($error)->toBeInstanceOf(PrismException::class);
});

it('refuses a stored function_call with unreadable arguments even where a call has its call_id (Responses)', function (): void {
    [$sent, $error] = tieSend('openai', [
        new UserMessage('go'),
        new AssistantMessage('', tieCalls(false), ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_b', 'name' => 'f', 'arguments' => '{bad'],
        ]]),
        tieResults(),
    ]);

    expect($sent)->toBeFalse()
        ->and($error)->toBeInstanceOf(PrismException::class);
});

/** @return list<mixed> a call whose arguments cannot be read, answered, with $stored as its stored record */
function tieOwnRecord(string $provider, array $stored): array
{
    return [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('call_m', 'g', '{"q":')], [$provider === 'anthropic' ? 'content_blocks' : 'output_items' => [$stored]]),
        new ToolResultMessage([new ToolResult('call_m', 'g', [], 'The arguments could not be read.')]),
    ];
}

it('replays the provider\'s own record of a call whose arguments cannot be read', function (string $provider, array $stored): void {
    [$sent, $error] = tieSend($provider, tieOwnRecord($provider, $stored));

    // Sent: the faked provider then answers with an error, which is no replay refusal.
    expect($sent)->toBeTrue()
        ->and($error?->code())->toBeNull();
})->with([
    'Anthropic' => ['anthropic', ['type' => 'tool_use', 'id' => 'call_m', 'name' => 'g', 'input' => '{"q":']],
    'Responses' => ['openai', ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_m', 'name' => 'g', 'arguments' => '{"q":']],
]);

// A call whose arguments cannot be read is compared with nothing: a stored
// call that claims its id and is not its identical record is refused as a
// call with malformed arguments, under its name or another.
it('never ties a placeholder, another name or other text to a call whose arguments cannot be read', function (string $provider, array $stored, string $code): void {
    [$sent, $error] = tieSend($provider, tieOwnRecord($provider, $stored));

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe($code);
})->with([
    'Anthropic, an empty placeholder' => ['anthropic', ['type' => 'tool_use', 'id' => 'call_m', 'name' => 'g', 'input' => []], 'malformed_tool_call_arguments'],
    'Anthropic, another name' => ['anthropic', ['type' => 'tool_use', 'id' => 'call_m', 'name' => 'f', 'input' => '{"q":'], 'malformed_tool_call_arguments'],
    'Anthropic, other text' => ['anthropic', ['type' => 'tool_use', 'id' => 'call_m', 'name' => 'g', 'input' => '{"q":1'], 'malformed_tool_call_arguments'],
    'Responses, an empty placeholder' => ['openai', ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_m', 'name' => 'g', 'arguments' => '{}'], 'malformed_tool_call_arguments'],
    'Responses, another name' => ['openai', ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_m', 'name' => 'f', 'arguments' => '{"q":'], 'malformed_tool_call_arguments'],
    'Responses, other text' => ['openai', ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_m', 'name' => 'g', 'arguments' => '{"q":1'], 'malformed_tool_call_arguments'],
]);

it('refuses a stored content block that is not an object', function (): void {
    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [], ['content_blocks' => ['text']]),
        new UserMessage('more'),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('unreplayable_stored_content');
});

dataset('server results without an id', [
    'no tool_use_id' => [[]],
    'an empty tool_use_id' => [['tool_use_id' => '']],
    'a tool_use_id that is not text' => [['tool_use_id' => 5]],
]);

it('refuses a stored server tool result with no usable tool_use_id in content blocks', function (array $id): void {
    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('', [], ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'q']],
            ['type' => 'web_search_tool_result', ...$id, 'content' => []],
            ['type' => 'text', 'text' => 'found'],
        ]]),
        new UserMessage('more'),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('invalid_tool_call_id');
})->with('server results without an id');

it('refuses a stored server tool result with no usable tool_use_id in provider tool results', function (array $id): void {
    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('found', [], [
            'provider_tool_calls' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'q']],
            ],
            'provider_tool_results' => [
                ['type' => 'web_search_tool_result', ...$id, 'content' => []],
            ],
        ]),
        new UserMessage('more'),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('invalid_tool_call_id');
})->with('server results without an id');

dataset('server calls without an id', [
    'no id' => [[]],
    'a null id' => [['id' => null]],
    'an empty id' => [['id' => '']],
    'an id that is not text' => [['id' => 5]],
]);

it('refuses a stored server tool call with no usable id', function (string $type, string $where, array $id): void {
    $call = ['type' => $type, ...$id, 'name' => 'web_search', 'input' => ['query' => 'q']];
    $stored = $where === 'content blocks'
        ? ['content_blocks' => [$call, ['type' => 'text', 'text' => 'found']]]
        : ['provider_tool_calls' => [$call]];

    [$sent, $error] = tieSend('anthropic', [
        new UserMessage('go'),
        new AssistantMessage('found', [], $stored),
        new UserMessage('more'),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('invalid_tool_call_id');
})->with(['server_tool_use', 'mcp_tool_use'])->with(['content blocks', 'provider tool calls'])->with('server calls without an id');

/*
 * A stored entry whose arguments cannot be read, holding no call, under a
 * call's own id is a call with malformed arguments: refused as one before
 * any result is paired with it. Only the provider's identical record of a
 * malformed call ties, and replays.
 */
it('refuses an unreadable stored entry holding no call under a call\'s id before its results are paired', function (string $provider): void {
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => '{bad']]]
        : ['output_items' => [['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'a', 'name' => 'f', 'arguments' => '{bad']]];

    [$sent, $error] = tieSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('a', 'f', ['q' => '1'], $provider === 'openai' ? 'a' : null)], $stored),
        new ToolResultMessage([
            new ToolResult('a', 'f', ['q' => '1'], 'one', $provider === 'openai' ? 'a' : null),
            new ToolResult('a', 'f', ['q' => '1'], 'two', $provider === 'openai' ? 'a' : null),
        ]),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('malformed_tool_call_arguments');
})->with(['anthropic', 'openai']);

/*
 * A stored block or item that holds no call, under an id a call of its turn
 * has, answers nothing: a result beyond the calls of that id is one too many.
 */
dataset('a stored call beside a call of its id', [
    'anthropic, unreadable call and its record' => ['anthropic', true],
    'anthropic, readable call and its record' => ['anthropic', false],
    'openai, unreadable call and its record' => ['openai', true],
    'openai, readable call and its record' => ['openai', false],
]);

it('gives a stored entry holding no call no result under a call\'s id', function (string $provider, bool $malformed): void {
    $arguments = $malformed ? '{bad' : '{"q":"1"}';
    $call = new ToolCall($provider === 'openai' ? 'fc_b' : 'b', 'g', $malformed ? '{bad' : ['q' => '1'], $provider === 'openai' ? 'b' : null);
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [
            ['type' => 'tool_use', 'id' => 'b', 'name' => 'g', 'input' => $malformed ? '{bad' : ['q' => '1']],
            ['type' => 'tool_use', 'id' => 'b', 'name' => 'g', 'input' => ['d' => 1]],
        ]]
        : ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_b', 'call_id' => 'b', 'name' => 'g', 'arguments' => $arguments],
            ['type' => 'function_call', 'id' => 'fc_x', 'call_id' => 'b', 'name' => 'g', 'arguments' => '{"d":1}'],
        ]];
    $result = fn (string $output): ToolResult => new ToolResult($call->id, 'g', [], $output, $call->resultId);

    [$sent, $error] = tieSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [$call], $stored),
        new ToolResultMessage([$result('one'), $result('two')]),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('duplicate_tool_call_id');
})->with('a stored call beside a call of its id');

// A lone call's result is not checked against the call's arguments.
it('sends a lone call\'s result whatever arguments it names', function (string $provider): void {
    [$sent, $error] = tieSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('a', 'f', ['q' => '1'], $provider === 'openai' ? 'a' : null)]),
        new ToolResultMessage([new ToolResult('a', 'f', ['q' => '2'], 'one', $provider === 'openai' ? 'a' : null)]),
    ]);

    expect($sent)->toBeTrue()
        ->and($error?->code())->toBeNull();
})->with(['anthropic', 'openai']);

/*
 * An unreadable stored entry under a call's id that ties to no call has
 * nothing to send in its place: refused as a call with malformed arguments,
 * even where the call's result is given.
 */
it('refuses an unreadable stored entry under a call\'s id that ties to no call as malformed', function (string $provider): void {
    $stored = $provider === 'anthropic'
        ? ['content_blocks' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => '{bad']]]
        : ['output_items' => [['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'a', 'name' => 'f', 'arguments' => '{bad']]];

    [$sent, $error] = tieSend($provider, [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('a', 'f', ['q' => '1'], $provider === 'openai' ? 'a' : null)], $stored),
        new ToolResultMessage([new ToolResult('a', 'f', ['q' => '1'], 'one', $provider === 'openai' ? 'a' : null)]),
    ]);

    expect($sent)->toBeFalse()
        ->and($error?->code())->toBe('malformed_tool_call_arguments');
})->with(['anthropic', 'openai']);
