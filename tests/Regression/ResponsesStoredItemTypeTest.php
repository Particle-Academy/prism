<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A stored OpenAI Responses item replays only under a type written exactly
 * as the provider writes it. Any other spelling of a type is refused with a
 * code and nothing is sent, rather than the item being left out.
 */

it('refuses a stored Responses item whose type is not written exactly, sending nothing', function (string $entry, mixed $type): void {
    config()->set('prism.providers.openai.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::fake(['*' => Http::response('{}', 500)])->preventStrayRequests();

    $messages = [
        new UserMessage('Look it up.'),
        new AssistantMessage('', [new ToolCall('fc_1', 'lookup', '{"q":"a"}', 'call_1')], ['output_items' => [
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"q":"a"}'],
            ['type' => $type, 'id' => 'fc_9', 'call_id' => 'call_9', 'name' => 'other', 'arguments' => '{}'],
        ]]),
        new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a'], 'found', 'call_1')]),
        new UserMessage('Thanks.'),
    ];
    $code = null;

    try {
        $pending = Prism::text()->using('openai', 'm')->withMessages($messages);
        $entry === 'stream' ? iterator_to_array($pending->asStream(), false) : $pending->asText();
    } catch (PrismException $e) {
        $code = $e->code() ?? $e::class;
    } catch (\Throwable $e) {
        $code = $e::class;
    }

    expect(Http::recorded())->toHaveCount(0)
        ->and($code)->toBe('unreplayable_stored_content');
})->with(['text', 'stream'])->with([
    'a trailing space' => 'function_call ',
    'a leading space' => ' function_call',
    'capitals' => 'Function_Call',
    'a line break' => "function_call\n",
    'a hyphen' => 'function-call',
    'a list' => [['function_call']],
    'a number' => 7,
]);
