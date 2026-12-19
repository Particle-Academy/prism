<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| A stored call under a call's id
|--------------------------------------------------------------------------
|
| A stored tool_use block (Anthropic) or function_call item (Responses, by
| call_id) records its call only when it carries the call's id, tool name
| and arguments. One under another tool's name records a call the turn did
| not make: refused as stored content, whatever its arguments, before its
| arguments are compared. One under the call's own name with other
| arguments contradicts the call: refused as a repeated id. Nothing is sent.
|
*/

/** @return array{0: ?string, 1: int} the refusal code and how many requests were sent */
function reusedIdRun(string $provider, string $name, array $arguments, bool $tail): array
{
    config()->set('prism.providers.openai.api_key', 'fake');
    config()->set('prism.providers.anthropic.api_key', 'fake');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 500)]);

    $tool = Tool::as('probe')->for('P')->withStringParameter('q', 'Q')->using(fn (string $q): string => 'ran');
    $messages = $provider === 'anthropic'
        ? [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('toolu_1', 'probe', ['q' => 'a'])], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $name, 'input' => $arguments],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_1', 'probe', ['q' => 'a'], 'ok a')]),
        ]
        : [
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_1')], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => $name, 'arguments' => json_encode($arguments), 'status' => 'completed'],
            ]]),
            new ToolResultMessage([new ToolResult('fc_1', 'probe', ['q' => 'a'], 'ok a', 'call_1')]),
        ];

    if ($tail) {
        $messages[] = new UserMessage('next');
    }

    $code = null;

    try {
        Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(1)->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $code = $e->code() ?? 'uncoded';
    }

    return [$code, count(Http::recorded())];
}

it('refuses a stored call under a call\'s id by what differs from the call', function (string $provider, string $name, array $arguments, string $expected, bool $tail): void {
    expect(reusedIdRun($provider, $name, $arguments, $tail))->toBe([$expected, 0]);
})->with(['anthropic', 'openai'])->with([
    'another tool\'s name, the call\'s arguments' => ['other_tool', ['q' => 'a'], 'unreplayable_stored_content'],
    'the call\'s name, other arguments' => ['probe', ['q' => 'z'], 'unreplayable_stored_content'],
    'another tool\'s name and other arguments' => ['other_tool', ['q' => 'z'], 'unreplayable_stored_content'],
])->with(['ending with its result' => false, 'and a user turn after' => true]);

it('sends a stored call that carries its call\'s id, name and arguments', function (string $provider, bool $tail): void {
    // The request is sent; the fake answers 500, which is not a replay code.
    [$code, $sent] = reusedIdRun($provider, 'probe', ['q' => 'a'], $tail);

    expect($sent)->toBe(1)
        ->and($code)->not->toBe('unreplayable_stored_content');
})->with(['anthropic', 'openai'])->with(['ending with its result' => false, 'and a user turn after' => true]);
