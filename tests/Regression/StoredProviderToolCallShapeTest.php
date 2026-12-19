<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A stored Anthropic provider tool call (`provider_tool_calls`) replays as a
 * server tool use block. One whose input is not an object, or whose tool
 * name is not text, cannot be sent as it was received: the request is
 * refused with a code and nothing is sent.
 */

/**
 * @param  array<string, mixed>  $entry
 * @return array{0: ?string, 1: list<string>}
 */
function storedProviderToolSend(array $entry): array
{
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    Http::fake(['*' => Http::response('{"id":"m","type":"message","role":"assistant","model":"m","stop_reason":"end_turn","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1},"content":[{"type":"text","text":"ok"}]}')])
        ->preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withMessages([
            new UserMessage('a'),
            new AssistantMessage('x', [], ['provider_tool_calls' => [$entry]]),
            new UserMessage('b'),
        ])->asText();
    } catch (PrismException $e) {
        $code = $e->code() ?? $e::class;
    } catch (\Throwable $e) {
        $code = $e::class;
    }

    return [$code, Http::recorded()->map(fn (array $pair): string => (string) $pair[0]->body())->values()->all()];
}

it('sends a stored provider tool call whose input is an object, as stored', function (array $typed): void {
    [$code, $sent] = storedProviderToolSend([...$typed, 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']]);

    expect($code)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{"query":"x"}}');
})->with(['untyped' => [[]], 'typed' => [['type' => 'server_tool_use']]]);

it('refuses a stored provider tool call whose input is not an object, sending nothing', function (array $typed, mixed $input): void {
    [$code, $sent] = storedProviderToolSend([...$typed, 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => $input]);

    expect($sent)->toBe([])
        ->and($code)->toBe('unreplayable_stored_content');
})->with(['untyped' => [[]], 'typed' => [['type' => 'server_tool_use']]])
    ->with(['a list' => [['x']], 'text holding a list' => ['["x"]'], 'a number' => [7], 'text holding a number' => ['7']]);

it('refuses a stored provider tool call whose tool name is not text, sending nothing', function (array $typed, array $name): void {
    [$code, $sent] = storedProviderToolSend([...$typed, 'id' => 'srvtoolu_1', ...$name, 'input' => ['query' => 'x']]);

    expect($sent)->toBe([])
        ->and($code)->toBe('unreplayable_stored_content');
})->with(['untyped' => [[]], 'typed' => [['type' => 'server_tool_use']]])
    ->with(['a list' => [['name' => ['web_search']]], 'a number' => [['name' => 7]], 'absent' => [[]]]);
