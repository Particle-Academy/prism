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
use Throwable;

/*
|--------------------------------------------------------------------------
| No provider is sent two tool calls, or two tool results, with one id
|--------------------------------------------------------------------------
|
| A result names its call by id. With two calls (or two results) sharing an
| id, nothing on the wire says which result answers which call, so the
| request is refused before anything is sent, with a typed error. Judged on
| what goes out: nothing is sent, and the error carries its code.
|
*/

const DUPLICATE_ID_TEXT = 'Two tool calls or two tool results in this request would be sent with the same id, so they could not be told apart.';

/** Every map that sends tool-call ids, by label. */
function duplicateIdProviders(): array
{
    return ['anthropic', 'openai', 'openai-chat', 'mistral', 'azure', 'deepseek', 'groq', 'openrouter', 'openrouter-cached', 'qwen', 'requesty', 'requesty-cached', 'xai', 'z'];
}

function configureDuplicateIdProvider(string $label): string
{
    config()->set('prism.providers.openai.api_format', $label === 'openai-chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://azure.test/openai');

    foreach (['openai', 'anthropic', 'groq', 'mistral', 'openrouter', 'requesty', 'deepseek', 'qwen', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.$name.api_key", 'fake');
    }

    return match ($label) {
        'openai-chat' => 'openai',
        'openrouter-cached' => 'openrouter',
        'requesty-cached' => 'requesty',
        default => $label,
    };
}

/** A call, with the Responses call_id the OpenAI Responses map sends. */
function dupCall(string $id, int $a, ?string $callId = null): ToolCall
{
    return new ToolCall($id, 'probe', ['a' => $a], $callId ?? 'call_'.$id);
}

function dupResult(string $id, ?string $callId = null): ToolResult
{
    return new ToolResult($id, 'probe', [], 'ok '.$id, $callId ?? 'call_'.$id);
}

/**
 * @param  list<ToolResult>  $results
 */
function dupResults(string $label, array $results): ToolResultMessage
{
    $message = new ToolResultMessage($results);

    return str_ends_with($label, '-cached') ? $message->withProviderOptions(['cacheType' => 'ephemeral']) : $message;
}

/** @return array<string, callable(string): list<mixed>> */
function duplicateIdConversations(): array
{
    return [
        'two calls with one id in one step' => fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 1), dupCall('c1', 2)]),
            dupResults($label, [dupResult('c1'), dupResult('c1')]),
        ],
        'a changed copy of a call in a later step' => fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 1)]),
            dupResults($label, [dupResult('c1')]),
            new AssistantMessage('', [dupCall('c1', 2)]),
            dupResults($label, [dupResult('c1')]),
        ],
        'two calls with one id, results with two' => fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 1), dupCall('c1', 2)]),
            dupResults($label, [dupResult('c1'), dupResult('c2')]),
        ],
        'two results with one id, calls with two' => fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 1), dupCall('c2', 2)]),
            dupResults($label, [dupResult('c1'), dupResult('c1')]),
        ],
    ];
}

/**
 * @param  list<mixed>  $messages
 */
function sendDuplicateIdRequest(string $label, string $mode, array $messages): ?Throwable
{
    $provider = configureDuplicateIdProvider($label);
    $pending = Prism::text()->using($provider, 'm')->withMessages($messages);

    try {
        if ($mode === 'stream') {
            foreach ($pending->asStream() as $event) {
                // drain
            }
        } else {
            $pending->asText();
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
});

foreach (duplicateIdConversations() as $case => $conversation) {
    it("refuses before sending: {$case}", function (string $label, string $mode) use ($conversation): void {
        $error = sendDuplicateIdRequest($label, $mode, $conversation($label));

        Http::assertNothingSent();
        expect($error)->toBeInstanceOf(PrismException::class)
            ->and($error?->errorCode())->toBe('duplicate_tool_call_id')
            ->and($error?->getMessage())->toBe(DUPLICATE_ID_TEXT);
    })->with(duplicateIdProviders())->with(['text', 'stream']);
}

it('sends a request whose calls and results all have their own ids', function (string $label, string $mode): void {
    $error = sendDuplicateIdRequest($label, $mode, [
        new UserMessage('go'),
        new AssistantMessage('', [dupCall('c1', 1), dupCall('c2', 2)]),
        dupResults($label, [dupResult('c1'), dupResult('c2')]),
        new AssistantMessage('', [dupCall('c3', 1)]),
        dupResults($label, [dupResult('c3')]),
    ]);

    expect(Http::recorded())->not->toBeEmpty()
        ->and($error instanceof PrismException ? $error->errorCode() : null)->not->toBe('duplicate_tool_call_id');
})->with(duplicateIdProviders())->with(['text', 'stream']);

describe('OpenAI Responses item ids', function (): void {
    it('refuses two function calls sharing a call_id under different item ids', function (): void {
        $error = sendDuplicateIdRequest('openai', 'text', [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('fc_1', 1, 'call_1'), dupCall('fc_2', 2, 'call_1')]),
            new ToolResultMessage([dupResult('fc_1', 'call_1'), dupResult('fc_2', 'call_2')]),
        ]);

        Http::assertNothingSent();
        expect($error?->errorCode())->toBe('duplicate_tool_call_id');
    });

    it('refuses two function calls sharing an item id under different call_ids', function (): void {
        $error = sendDuplicateIdRequest('openai', 'text', [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('fc_1', 1, 'call_1'), dupCall('fc_1', 2, 'call_2')]),
            new ToolResultMessage([dupResult('fc_1', 'call_1'), dupResult('fc_1', 'call_2')]),
        ]);

        Http::assertNothingSent();
        expect($error?->errorCode())->toBe('duplicate_tool_call_id');
    });

    it('refuses replayed output items that repeat a function call', function (): void {
        $item = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'probe', 'arguments' => '{"a":1}', 'status' => 'completed'];
        $replayed = fn (): AssistantMessage => new AssistantMessage('', [dupCall('fc_1', 1, 'call_1')], ['output_items' => [$item]]);

        $error = sendDuplicateIdRequest('openai', 'text', [
            new UserMessage('go'),
            $replayed(),
            new ToolResultMessage([dupResult('fc_1', 'call_1')]),
            $replayed(),
            new ToolResultMessage([dupResult('fc_1', 'call_1')]),
        ]);

        Http::assertNothingSent();
        expect($error?->errorCode())->toBe('duplicate_tool_call_id');
    });

    it('sends calls without an item id, which is optional on input', function (): void {
        $error = sendDuplicateIdRequest('openai', 'text', [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('', 1, 'call_1'), dupCall('', 2, 'call_2')]),
            new ToolResultMessage([dupResult('', 'call_1'), dupResult('', 'call_2')]),
        ]);

        expect(Http::recorded())->not->toBeEmpty()
            ->and($error instanceof PrismException ? $error->errorCode() : null)->not->toBe('duplicate_tool_call_id');
    });
});

it('refuses Anthropic replayed content blocks that repeat a tool_use', function (): void {
    $block = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'probe', 'input' => ['a' => 1]];
    $replayed = fn (): AssistantMessage => new AssistantMessage('', [new ToolCall('toolu_1', 'probe', ['a' => 1])], ['content_blocks' => [$block]]);

    $error = sendDuplicateIdRequest('anthropic', 'text', [
        new UserMessage('go'),
        $replayed(),
        new ToolResultMessage([new ToolResult('toolu_1', 'probe', [], 'ok')]),
        $replayed(),
        new ToolResultMessage([new ToolResult('toolu_1', 'probe', [], 'ok')]),
    ]);

    Http::assertNothingSent();
    expect($error?->errorCode())->toBe('duplicate_tool_call_id');
});
