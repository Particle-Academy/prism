<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * The older stored form of Anthropic thinking, a `thinking` text beside a
 * `thinking_signature` text, replays as one thinking block. Anything but two
 * texts there is refused with a code, and nothing is sent.
 */

/**
 * @return array{0: ?string, 1: list<string>}
 */
function legacyThinkingSend(mixed $thinking, mixed $signature): array
{
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    Http::fake(['*' => Http::response('{"id":"m","type":"message","role":"assistant","model":"m","stop_reason":"end_turn","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1},"content":[{"type":"text","text":"ok"}]}')])
        ->preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withMessages([
            new UserMessage('a'),
            new AssistantMessage('x', [], ['thinking' => $thinking, 'thinking_signature' => $signature]),
            new UserMessage('b'),
        ])->asText();
    } catch (PrismException $e) {
        $code = $e->code() ?? $e::class;
    } catch (\Throwable $e) {
        $code = $e::class;
    }

    return [$code, Http::recorded()->map(fn (array $pair): string => (string) $pair[0]->body())->values()->all()];
}

it('sends the older thinking pair as one thinking block', function (): void {
    [$code, $sent] = legacyThinkingSend('Considering.', 'sig-1');

    expect($code)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('{"type":"thinking","thinking":"Considering.","signature":"sig-1"}');
});

it('refuses the older thinking pair unless both are text, sending nothing', function (mixed $thinking, mixed $signature): void {
    [$code, $sent] = legacyThinkingSend($thinking, $signature);

    expect($sent)->toBe([])
        ->and($code)->toBe('unreplayable_stored_content');
})->with([
    'thinking a block' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'pay', 'input' => []], 'sig-1'],
    'thinking a number' => [7, 'sig-1'],
    'signature a list' => ['Considering.', ['sig-1']],
    'signature a number' => ['Considering.', 7],
    'signature an object' => ['Considering.', (object) ['a' => 1]],
]);
