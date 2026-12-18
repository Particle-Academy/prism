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
| A call whose arguments cannot be used, beside stored content
|--------------------------------------------------------------------------
|
| A call whose arguments cannot be used, answered by its own result, is sent
| with empty arguments beside that result when no stored entry anywhere in
| the request claims its id (Responses: its call_id), whatever else the
| stored list holds. One a stored entry claims is compared with nothing:
| unless the entry is the call's identical record, it is refused as a call
| with malformed arguments. One nothing answers is refused the same way.
|
*/

/** @return array{0: ?string, 1: list<string>} the refusal code, and the calls and results sent */
function unusableArgsSend(string $provider, array $messages): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);

    try {
        Prism::text()->using($provider, 'm')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        if ($e->code() !== null) {
            return [$e->code(), []];
        }
    }

    $body = json_decode((string) Http::recorded()[0][0]->body(), false);
    $wire = [];

    if ($provider === 'openai') {
        foreach ($body->input as $item) {
            if (($item->type ?? null) === 'function_call') {
                $wire[] = 'call '.$item->call_id.' '.$item->name.' '.$item->arguments;
            } elseif (($item->type ?? null) === 'function_call_output') {
                $wire[] = 'result '.$item->call_id;
            }
        }

        return [null, $wire];
    }

    foreach ($body->messages as $message) {
        foreach (is_array($message->content) ? $message->content : [] as $block) {
            if ($block->type === 'tool_use') {
                $wire[] = 'call '.$block->id.' '.$block->name.' '.json_encode($block->input);
            } elseif ($block->type === 'tool_result') {
                $wire[] = 'result '.$block->tool_use_id;
            }
        }
    }

    return [null, $wire];
}

/** @return list<mixed> a turn with an unusable call 'a' (and a usable call 'b' when $other), its stored list, and, when $answered, its results */
function unusableArgsTurn(string $provider, array $stored, bool $answered = true, bool $other = false): array
{
    $openai = $provider === 'openai';
    $calls = [new ToolCall('a', 'f', '{bad', $openai ? 'call_a' : null)];
    $results = [new ToolResult('a', 'f', [], 'could not run', $openai ? 'call_a' : null)];

    if ($other) {
        $calls[] = new ToolCall('b', 'g', ['q' => 'b'], $openai ? 'call_b' : null);
        $results[] = new ToolResult('b', 'g', ['q' => 'b'], 'ok b', $openai ? 'call_b' : null);
    }

    return [
        new UserMessage('go'),
        new AssistantMessage('', $calls, [$openai ? 'output_items' : 'content_blocks' => $stored]),
        ...($answered ? [new ToolResultMessage($results)] : []),
        new UserMessage('next'),
    ];
}

dataset('stored lists claiming no call id', [
    'Anthropic, an empty list' => ['anthropic', [], false],
    'Anthropic, text only' => ['anthropic', [['type' => 'text', 'text' => 'looking']], false],
    'Anthropic, another call' => ['anthropic', [['type' => 'tool_use', 'id' => 'b', 'name' => 'g', 'input' => ['q' => 'b']]], true],
    'Responses, a message only' => ['openai', [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'looking', 'annotations' => []]]]], false],
    'Responses, another call' => ['openai', [['type' => 'function_call', 'id' => 'fc_b', 'call_id' => 'call_b', 'name' => 'g', 'arguments' => '{"q":"b"}']], true],
]);

it('sends an answered call with unusable arguments as empty arguments when no stored entry claims its id', function (string $provider, array $stored, bool $other): void {
    [$code, $wire] = unusableArgsSend($provider, unusableArgsTurn($provider, $stored, true, $other));

    expect($code)->toBeNull()
        ->and($wire)->toContain($provider === 'openai' ? 'call call_a f {}' : 'call a f {}')
        ->and($wire)->toContain($provider === 'openai' ? 'result call_a' : 'result a');
})->with('stored lists claiming no call id');

it('refuses an unanswered call with unusable arguments beside stored content', function (string $provider, array $stored, bool $other): void {
    [$code] = unusableArgsSend($provider, unusableArgsTurn($provider, $stored, false, $other));

    expect($code)->toBe('malformed_tool_call_arguments');
})->with('stored lists claiming no call id');

it('refuses an answered call with unusable arguments whose id a stored entry claims', function (string $provider, array $entry): void {
    [$code] = unusableArgsSend($provider, unusableArgsTurn($provider, [$entry]));

    expect($code)->toBe('malformed_tool_call_arguments');
})->with([
    'Anthropic, its name, other arguments' => ['anthropic', ['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => ['q' => 'z']]],
    'Anthropic, another name, readable arguments' => ['anthropic', ['type' => 'tool_use', 'id' => 'a', 'name' => 'other_tool', 'input' => ['q' => 'z']]],
    'Anthropic, its name, other unreadable text' => ['anthropic', ['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => '{worse']],
    'Responses, its name, other arguments' => ['openai', ['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{"q":"z"}']],
    'Responses, another name, readable arguments' => ['openai', ['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'other_tool', 'arguments' => '{"q":"z"}']],
    'Responses, its name, other unreadable text' => ['openai', ['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{worse']],
]);

it('sends an answered call with unusable arguments held by its identical stored record', function (string $provider, array $entry): void {
    [$code, $wire] = unusableArgsSend($provider, unusableArgsTurn($provider, [$entry]));

    expect($code)->toBeNull()
        ->and($wire)->toContain($provider === 'openai' ? 'result call_a' : 'result a');
})->with([
    'Anthropic' => ['anthropic', ['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => '{bad']],
    'Responses' => ['openai', ['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{bad']],
]);

it('refuses an answered call with unusable arguments whose id a stored entry of another turn claims', function (string $provider): void {
    $openai = $provider === 'openai';
    $earlier = $openai
        ? ['output_items' => [['type' => 'function_call', 'id' => 'fc_x', 'call_id' => 'call_a', 'name' => 'f', 'arguments' => '{"q":"x"}']]]
        : ['content_blocks' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'f', 'input' => ['q' => 'x']]]];

    [$code] = unusableArgsSend($provider, [
        new UserMessage('first'),
        new AssistantMessage('', [], $earlier),
        new ToolResultMessage([new ToolResult('a', 'f', ['q' => 'x'], 'ok x', $openai ? 'call_a' : null)]),
        ...unusableArgsTurn($provider, $openai
            ? [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'looking', 'annotations' => []]]]]
            : []),
    ]);

    expect($code)->toBe('malformed_tool_call_arguments');
})->with(['anthropic', 'openai']);
