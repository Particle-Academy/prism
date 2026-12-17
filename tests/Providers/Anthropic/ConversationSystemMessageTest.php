<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| G-441: a SystemMessage inside messages, on Anthropic
|--------------------------------------------------------------------------
|
| A mid-conversation system message must follow a user message and be last or
| be followed by an assistant turn, and only some models accept one at all.
| Anything the provider would refuse is refused here, before a request is
| sent; anything it accepts is sent in place. The oracle reads only the wire.
|
*/

function fakeConversationOk(): void
{
    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::response([
        'id' => 'msg_system',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => 'ok']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ])]);
}

/** @return array{0: array<string, mixed>, 1: ClientRequest} */
function sentConversation(): array
{
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(1);

    return [$recorded[0][0]->data(), $recorded[0][0]];
}

function sendConversation(array $messages, string $model = 'claude-opus-5-5'): void
{
    Prism::text()->using('anthropic', $model)->withMessages($messages)->asText();
}

it('sends a system message after the newest user message, in place', function (): void {
    fakeConversationOk();

    sendConversation([
        new UserMessage('first'),
        new AssistantMessage('reply'),
        new UserMessage('newest'),
        new SystemMessage('per-turn context'),
    ]);

    [$body, $request] = sentConversation();

    expect($body['messages'])->toHaveCount(4)
        ->and($body['messages'][3])->toBe(['role' => 'system', 'content' => [['type' => 'text', 'text' => 'per-turn context']]])
        ->and($request->header('anthropic-beta'))->toBe([]);
});

it('accepts a system message between a user turn and an assistant turn', function (): void {
    fakeConversationOk();

    sendConversation([
        new UserMessage('question'),
        new SystemMessage('context'),
        new AssistantMessage('answer'),
        new UserMessage('next'),
    ]);

    expect(array_column(sentConversation()[0]['messages'], 'role'))->toBe(['user', 'system', 'assistant', 'user']);
});

it('accepts a system message after tool results', function (): void {
    fakeConversationOk();

    sendConversation([
        new UserMessage('question'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], 'result')]),
        new SystemMessage('context'),
    ]);

    expect(array_column(sentConversation()[0]['messages'], 'role'))->toBe(['user', 'assistant', 'user', 'system']);
});

it('refuses an illegal placement before sending', function (array $messages): void {
    fakeConversationOk();

    expect(fn () => sendConversation($messages))->toThrow(PrismException::class);

    Http::assertNothingSent();
})->with([
    'first' => [[new SystemMessage('context'), new UserMessage('q')]],
    'only entry' => [[new SystemMessage('context')]],
    'after an assistant turn' => [[new UserMessage('q'), new AssistantMessage('a'), new SystemMessage('context')]],
    'before the newest user message' => [[new UserMessage('q'), new AssistantMessage('a'), new SystemMessage('context'), new UserMessage('newest')]],
    'followed by a user turn' => [[new UserMessage('q'), new SystemMessage('context'), new UserMessage('more')]],
    'two in a row' => [[new UserMessage('q'), new SystemMessage('one'), new SystemMessage('two')]],
    'before an empty assistant turn that is dropped' => [[new UserMessage('q'), new SystemMessage('context'), new AssistantMessage(''), new UserMessage('more')]],
]);

it('refuses a model that does not accept one', function (string $model): void {
    fakeConversationOk();

    expect(fn () => sendConversation([new UserMessage('q'), new SystemMessage('context')], $model))
        ->toThrow(PrismException::class, 'does not accept a SystemMessage');

    Http::assertNothingSent();
})->with([
    'sonnet 5' => 'claude-sonnet-5',
    'unknown' => 'claude-someday-9',
    'a lookalike with a suffix' => 'claude-opus-5-5-evil',
    'padded' => ' claude-opus-5-5x',
]);

it('accepts a dated snapshot of an allowlisted model', function (): void {
    fakeConversationOk();

    sendConversation([new UserMessage('q'), new SystemMessage('context')], 'claude-opus-5-5-20270101');

    expect(sentConversation()[0]['messages'][1]['role'])->toBe('system');
});

it('refuses an empty system message, an explicit mark on one, and a bad clearAt', function (SystemMessage $system): void {
    fakeConversationOk();

    expect(fn () => sendConversation([new UserMessage('q'), $system]))->toThrow(PrismException::class);

    Http::assertNothingSent();
})->with([
    'empty' => fn (): SystemMessage => new SystemMessage(''),
    'cacheType' => fn (): SystemMessage => (new SystemMessage('context'))->withProviderOptions(['cacheType' => 'ephemeral']),
    'clearAt' => fn (): SystemMessage => (new SystemMessage('context'))->withProviderOptions(['clearAt' => 'never']),
]);

it('never puts a mark on an in-conversation system message, and lets a volatile one end the stable prefix', function (): void {
    fakeConversationOk();

    sendConversation([
        (new UserMessage('manual'))->withCacheHint(CacheStability::Stable),
        (new AssistantMessage('ok'))->withCacheHint(CacheStability::Stable),
        (new UserMessage('newest'))->withCacheHint(CacheStability::Stable),
        (new SystemMessage('context'))->withCacheHint(CacheStability::Stable),
    ]);

    $messages = sentConversation()[0]['messages'];

    expect($messages[3])->not->toHaveKey('content.0.cache_control')
        ->and(json_encode($messages[3]) ?: '')->not->toContain('cache_control')
        ->and(json_encode($messages[2]) ?: '')->toContain('cache_control');
});

it('sends clear_at with its beta', function (): void {
    fakeConversationOk();

    sendConversation([
        new UserMessage('q'),
        (new SystemMessage('reminder'))->withProviderOptions(['clearAt' => 'next_user_message']),
    ]);

    [$body, $request] = sentConversation();

    expect($body['messages'][1]['clear_at'])->toBe('next_user_message')
        ->and($request->header('anthropic-beta')[0] ?? '')->toContain('mid-conversation-system-clear-at-2026-08-21');
});

it('answers the capability query per provider and model', function (): void {
    $manager = app(PrismManager::class);

    expect($manager->resolve(Provider::Anthropic)->acceptsSystemMessagesInConversation('claude-opus-5-5'))->toBeTrue()
        ->and($manager->resolve(Provider::Anthropic)->acceptsSystemMessagesInConversation('claude-sonnet-5'))->toBeFalse()
        ->and($manager->resolve(Provider::Anthropic)->acceptsSystemMessagesInConversation('not-a-model'))->toBeFalse()
        ->and($manager->resolve(Provider::OpenAI)->acceptsSystemMessagesInConversation('gpt-5.5'))->toBeTrue()
        ->and($manager->resolve(Provider::Mistral)->acceptsSystemMessagesInConversation('mistral-large-latest'))->toBeTrue()
        ->and($manager->resolve(Provider::Gemini)->acceptsSystemMessagesInConversation('gemini-2.0-flash'))->toBeFalse();
});

it('names each refusal with the shared error code', function (array $messages, string $model, string $code): void {
    fakeConversationOk();

    try {
        sendConversation($messages, $model);
        $this->fail('expected a refusal');
    } catch (PrismException $e) {
        expect($e->errorCode())->toBe($code);
    }

    Http::assertNothingSent();
})->with([
    'unsupported model' => [[new UserMessage('q'), new SystemMessage('c')], 'claude-sonnet-5', 'unknown_message_type'],
    'first' => [[new SystemMessage('c'), new UserMessage('q')], 'claude-opus-5-5', 'misplaced_system_message'],
    'followed by user' => [[new UserMessage('q'), new SystemMessage('c'), new UserMessage('r')], 'claude-opus-5-5', 'misplaced_system_message'],
    'empty' => [[new UserMessage('q'), new SystemMessage('')], 'claude-opus-5-5', 'invalid_system_message'],
]);

it('accepts a system message after an assistant turn that ends in a server tool call', function (): void {
    fakeConversationOk();

    sendConversation([
        new UserMessage('question'),
        new AssistantMessage('', additionalContent: ['provider_tool_calls' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}'],
        ]]),
        new SystemMessage('context'),
    ]);

    [$body] = sentConversation();

    expect(array_column($body['messages'], 'role'))->toBe(['user', 'assistant', 'system'])
        ->and($body['messages'][1]['content'][0]['type'])->toBe('server_tool_use');
});

it('refuses a system message after an assistant turn whose server tool call is not last', function (): void {
    fakeConversationOk();

    expect(fn () => sendConversation([
        new UserMessage('question'),
        new AssistantMessage('done', additionalContent: ['provider_tool_calls' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}'],
        ], 'provider_tool_results' => [
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ]]),
        new SystemMessage('context'),
    ]))->toThrow(PrismException::class);

    Http::assertNothingSent();
});
