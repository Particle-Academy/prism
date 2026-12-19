<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A provider is sent a view of the conversation that it can replay: a call
 * whose arguments could not be read goes back with no arguments once a
 * result answers it, and a cache mark inside tool output is removed. Those
 * are copies. What a caller reads back (the response's messages and each
 * step's messages) holds the very message objects the caller handed in,
 * so a caller can tell its own messages from the ones the run added.
 *
 * Driven through Prism::text() and Prism::structured() over faked HTTP,
 * offline, on providers built in.
 */

/**
 * The caller's conversation: an answered call with unreadable arguments,
 * and a result whose output carries a cache mark.
 *
 * @return list<Message>
 */
function callerMessagesWithDerivedViews(string $provider): array
{
    $responses = $provider === 'openai';

    return [
        new UserMessage('First question'),
        new AssistantMessage('', [new ToolCall($responses ? 'fc_a' : 'call_a', 'lookup', '{"key":', $responses ? 'call_a' : null)]),
        new ToolResultMessage([new ToolResult($responses ? 'fc_a' : 'call_a', 'lookup', [], [['type' => 'text', 'text' => 'out', 'cache_control' => ['type' => 'ephemeral']]], $responses ? 'call_a' : null)]),
        new UserMessage('Second question'),
    ];
}

function callerMessagesReply(string $provider): array
{
    return $provider === 'anthropic'
        ? ['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => '{"answer":"done"}']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : ['id' => 'r1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'm',
            'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"answer":"done"}', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
}

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
});

it('gives back the caller\'s own message objects, not the copies a provider was sent', function (string $provider, string $path): void {
    Http::fake(['*' => Http::response(callerMessagesReply($provider))]);
    $handed = callerMessagesWithDerivedViews($provider);

    $response = $path === 'structured'
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('answer', 'The answer')], ['answer']))->withMessages($handed)->asStructured()
        : Prism::text()->using($provider, 'm')->withMessages($handed)->asText();

    // The provider was sent the replayable view: no arguments, no mark.
    $sent = (string) Http::recorded()->first()[0]->body();
    expect($sent)->not->toContain('cache_control')->not->toContain('{\"key\":');

    // A structured response keeps messages on its steps only.
    $readBack = [...($path === 'text' ? [$response->messages->all()] : []), ...$response->steps->map(fn ($step): array => $step->messages)->all()];

    expect($readBack)->not->toBe([]);

    foreach ($readBack as $messages) {
        foreach ($handed as $index => $message) {
            expect($messages[$index] ?? null)->toBe($message);
        }
    }
})->with(['anthropic', 'openai'])->with(['text', 'structured']);
