<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Http\Client\Request;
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
 * Stored provider content (Anthropic `content_blocks`, OpenAI Responses
 * `output_items`) is replayed in place of a turn's tool calls. A stored tool
 * call in it must pair with a call of that turn, by id and tool name, or the
 * request is not sent. Every test enters through Prism::text() and reads only
 * what reached the fake transport.
 */

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_key', 'fake-key');
});

/**
 * Fakes both providers and returns the request bodies that reached the transport.
 *
 * @return \ArrayObject<int, array<string, mixed>>
 */
function storedPairingTransport(): \ArrayObject
{
    $sent = new \ArrayObject;
    $fixtures = __DIR__.'/../Fixtures';

    Http::fake(function (Request $request) use ($sent, $fixtures) {
        $sent[] = json_decode((string) $request->body(), true);

        return Http::response((string) file_get_contents(
            str_contains($request->url(), 'v1/messages')
                ? "{$fixtures}/anthropic/generate-text-with-a-prompt-1.json"
                : "{$fixtures}/openai/generate-text-with-a-prompt-1.json"
        ));
    })->preventStrayRequests();

    return $sent;
}

/**
 * @param  array<int, mixed>  $messages
 * @return array{0: ?Throwable}
 */
function storedPairingSend(string $provider, array $messages): array
{
    try {
        Prism::text()
            ->using($provider, $provider === 'anthropic' ? 'claude-opus-5-5' : 'gpt-6.1-sol')
            ->withMessages($messages)
            ->asText();
    } catch (Throwable $e) {
        return [$e];
    }

    return [null];
}

function storedPairingCode(?Throwable $e): ?string
{
    return $e instanceof PrismException && method_exists($e, 'code') ? $e->code() : null;
}

/**
 * An Anthropic turn holding one real call, whose stored blocks are given.
 *
 * @param  array<int, array<string, mixed>>  $blocks
 * @return array<int, mixed>
 */
function storedPairingAnthropicHistory(array $blocks): array
{
    return [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => 'a'])], ['content_blocks' => $blocks]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'a'], 'found')]),
        new UserMessage('Thanks.'),
    ];
}

/**
 * A Responses turn holding one real call, whose stored items are given.
 *
 * @param  array<int, array<string, mixed>>  $items
 * @return array<int, mixed>
 */
function storedPairingResponsesHistory(array $items): array
{
    return [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('fc_1', 'lookup', '{"q":"a"}', 'call_1')], ['output_items' => $items]),
        new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'found', 'call_1')]),
        new UserMessage('Thanks.'),
    ];
}

describe('Anthropic stored content blocks', function (): void {
    it('sends a stored tool_use that is the turn\'s own call', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'text', 'text' => 'Checking.'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect($sent[0]['messages'][1]['content'][1])->toMatchArray(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup']);
    });

    it('refuses a stored tool_use under the call\'s id that names another tool, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'other_tool', 'input' => ['q' => 'a']],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored tool_use that no call of its turn made, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']],
            ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'other_tool', 'input' => []],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses two stored tool_use blocks that both claim one call, sending nothing', function (): void {
        $sent = storedPairingTransport();
        $block = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'a']];

        [$e] = storedPairingSend('anthropic', storedPairingAnthropicHistory([$block, $block]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored tool_use in a turn that holds no call at all, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('anthropic', [
            new UserMessage('Look it up.'),
            new AssistantMessage('', [], ['content_blocks' => [
                ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'other_tool', 'input' => []],
            ]]),
            new ToolResultMessage([new ToolResult('toolu_9', 'other_tool', [], 'found')]),
            new UserMessage('Thanks.'),
        ]);

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });
});

describe('OpenAI Responses stored output items', function (): void {
    it('sends a stored function_call that is the turn\'s own call', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
        expect($sent[0]['input'][1])->toMatchArray(['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup']);
    });

    it('sends a stored function_call kept without an item id', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
        ]));

        expect($e)->toBeNull();
        expect($sent)->toHaveCount(1);
    });

    it('refuses a stored function_call under the call\'s call_id that names another tool, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'other_tool', 'arguments' => '{"q":"a"}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored function_call that shares only the call\'s item id, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_9', 'name' => 'other_tool', 'arguments' => '{}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });

    it('refuses a stored function_call that no call of its turn made, sending nothing', function (): void {
        $sent = storedPairingTransport();

        [$e] = storedPairingSend('openai', storedPairingResponsesHistory([
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
            ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'other_tool', 'arguments' => '{}'],
        ]));

        expect($sent)->toHaveCount(0);
        expect(storedPairingCode($e))->toBe('unreplayable_stored_content');
    });
});
