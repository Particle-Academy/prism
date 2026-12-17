<?php

declare(strict_types=1);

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
 * An id that differs from another only by what a reader cannot see (a space
 * at either end, a control character anywhere) is not one to pair on: it is
 * refused before anything is sent, whether the caller or the provider chose it.
 */

function replayIdResponse(array $output): array
{
    return [
        'id' => 'resp_ids',
        'object' => 'response',
        'created_at' => 1,
        'status' => 'completed',
        'model' => 'test-model',
        'output' => $output,
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

function replayIdText(): array
{
    return replayIdResponse([['id' => 'msg_ids', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]);
}

dataset('replay ids a reader cannot tell apart', [
    'leading space' => [' call_1'],
    'trailing space' => ['call_1 '],
    'trailing tab' => ["call_1\t"],
    'trailing newline' => ["call_1\n"],
    'trailing next line (U+0085)' => ["call_1\u{0085}"],
    'trailing no-break space' => ["call_1\u{00A0}"],
    'trailing ideographic space' => ["call_1\u{3000}"],
    'trailing zero-width space' => ["call_1\u{200B}"],
    'leading byte order mark' => ["\u{FEFF}call_1"],
    'NUL inside' => ["call\u{0000}_1"],
    'escape inside' => ["call\u{001B}_1"],
    'DEL inside' => ["call\u{007F}_1"],
    'C1 inside' => ["call\u{009B}_1"],
]);

it('refuses a replayed id with space at an end or a control character, sending nothing', function (string $id): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withMessages([
            new UserMessage('Weather?'),
            new AssistantMessage('', [new ToolCall($id, 'weather', ['city' => 'Paris'])]),
            new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Paris'], 'sunny')]),
        ])->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('invalid_tool_call_id')
        ->and(Http::recorded())->toHaveCount(0);
})->with('replay ids a reader cannot tell apart');

it('runs no tool of a provider step whose call id has space at an end or a control character', function (string $id): void {
    Http::fake(['*' => Http::sequence()
        ->push(replayIdResponse([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => $id, 'name' => 'weather', 'arguments' => '{"city":"Paris"}']]))
        ->push(replayIdText()),
    ]);
    Http::preventStrayRequests();
    $ran = 0;
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withMaxSteps(3)
            ->withTools([Tool::as('weather')->for('Weather')->withStringParameter('city', 'City')->using(function () use (&$ran): string {
                $ran++;

                return 'sunny';
            })])
            ->withPrompt('Weather?')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('invalid_tool_call_id')
        ->and($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(1);
})->with('replay ids a reader cannot tell apart');

it('still sends ids with a space inside, or characters outside the refused sets', function (string $id): void {
    Http::fake(['*' => Http::response(replayIdText())]);
    Http::preventStrayRequests();

    Prism::text()->using('openai', 'test-model')->withMessages([
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall($id, 'weather', ['city' => 'Paris'])]),
        new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Paris'], 'sunny')]),
    ])->asText();

    $input = Http::recorded()[0][0]->data()['input'];

    expect(array_column($input, 'call_id'))->toBe([$id, $id]);
})->with([
    'space inside' => ['call 1'],
    'astral' => ["call_\u{1F600}"],
    'accented' => ['café_1'],
]);
