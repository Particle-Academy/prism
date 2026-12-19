<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A tool call's arguments go back to Anthropic as the model wrote them: an
 * empty object nested anywhere stays `{}`, an empty list stays `[]`, and an
 * object whose keys are numbers stays an object. Each test reads the input of
 * the tool_use block in the request bytes the provider receives next.
 */

const ANTHROPIC_CONTAINERS_INPUT = '{"filter":{},"tags":[],"pages":{"0":"a","1":"b"},"deep":{"x":{"1":{}}}}';

function anthropicContainersReply(): string
{
    return '{"id":"m1","type":"message","role":"assistant","model":"m","stop_reason":"tool_use","stop_sequence":null,'
        .'"usage":{"input_tokens":1,"output_tokens":1},'
        .'"content":[{"type":"tool_use","id":"toolu_1","name":"probe","input":'.ANTHROPIC_CONTAINERS_INPUT.'}]}';
}

function anthropicContainersStream(): string
{
    $events = [
        '{"type":"message_start","message":{"id":"m1","model":"m","role":"assistant","content":[],"usage":{"input_tokens":1,"output_tokens":1}}}',
        '{"type":"content_block_start","index":0,"content_block":{"type":"tool_use","id":"toolu_1","name":"probe","input":{}}}',
        '{"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":'.json_encode(ANTHROPIC_CONTAINERS_INPUT).'}}',
        '{"type":"content_block_stop","index":0}',
        '{"type":"message_delta","delta":{"stop_reason":"tool_use"},"usage":{"output_tokens":1}}',
        '{"type":"message_stop"}',
    ];

    return implode('', array_map(fn (string $event): string => 'event: '.json_decode($event, true)['type']."\ndata: ".$event."\n\n", $events));
}

function anthropicContainersDone(bool $stream): string
{
    if (! $stream) {
        return '{"id":"m2","type":"message","role":"assistant","model":"m","stop_reason":"end_turn","stop_sequence":null,'
            .'"usage":{"input_tokens":1,"output_tokens":1},"content":[{"type":"text","text":"done"}]}';
    }

    $events = [
        '{"type":"message_start","message":{"id":"m2","model":"m","role":"assistant","content":[],"usage":{"input_tokens":1,"output_tokens":1}}}',
        '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}',
        '{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"done"}}',
        '{"type":"content_block_stop","index":0}',
        '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":1}}',
        '{"type":"message_stop"}',
    ];

    return implode('', array_map(fn (string $event): string => 'event: '.json_decode($event, true)['type']."\ndata: ".$event."\n\n", $events));
}

/** The raw input text of the first tool_use block in a request body. */
function anthropicContainersSentInput(string $body): string
{
    $at = strpos($body, '"type":"tool_use"');
    expect($at)->not->toBeFalse();
    $start = strpos($body, '"input":', (int) $at) + strlen('"input":');
    $depth = 0;
    $inString = false;

    for ($i = $start; $i < strlen($body); $i++) {
        $char = $body[$i];
        if ($inString) {
            if ($char === '\\') {
                $i++;
            } elseif ($char === '"') {
                $inString = false;
            }

            continue;
        }
        if ($char === '"') {
            $inString = true;
        } elseif ($char === '{' || $char === '[') {
            $depth++;
        } elseif ($char === '}' || $char === ']') {
            $depth--;
            if ($depth === 0) {
                return substr($body, $start, $i - $start + 1);
            }
        }
    }

    return '';
}

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
    Http::preventStrayRequests();
});

it('sends a call\'s nested empty objects and number-keyed objects back to Anthropic as the model wrote them', function (bool $stream): void {
    $headers = ['Content-Type' => $stream ? 'text/event-stream' : 'application/json'];
    Http::fake(['*' => Http::sequence()
        ->push($stream ? anthropicContainersStream() : anthropicContainersReply(), 200, $headers)
        ->push(anthropicContainersDone($stream), 200, $headers)]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q', false)->using(fn (): string => 'ran');
    $pending = Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')->withTools([$tool])->withMaxSteps(2);

    $stream ? iterator_to_array($pending->asStream(), false) : $pending->asText();

    $bodies = Http::recorded()->map(fn (array $pair): string => (string) $pair[0]->body())->values();

    expect($bodies)->toHaveCount(2)
        ->and(anthropicContainersSentInput($bodies[1]))->toBe(ANTHROPIC_CONTAINERS_INPUT);
})->with(['text' => [false], 'stream' => [true]]);

it('sends a stored turn\'s nested empty objects and number-keyed objects back to Anthropic as the model wrote them', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(anthropicContainersReply(), 200, ['Content-Type' => 'application/json'])
        ->push(anthropicContainersDone(false), 200, ['Content-Type' => 'application/json'])
        ->push(anthropicContainersDone(false), 200, ['Content-Type' => 'application/json'])]);

    $tool = (new Tool)->as('probe')->for('probe')->withStringParameter('q', 'q', false)->using(fn (): string => 'ran');
    $response = Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asText();

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withTools([$tool])
        ->withMessages([...$response->messages, new UserMessage('again')])->asText();

    $bodies = Http::recorded()->map(fn (array $pair): string => (string) $pair[0]->body())->values();

    expect($bodies)->toHaveCount(3)
        ->and(anthropicContainersSentInput($bodies[2]))->toBe(ANTHROPIC_CONTAINERS_INPUT);
});
