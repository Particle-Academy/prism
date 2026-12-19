<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StreamEndEvent;

/*
|--------------------------------------------------------------------------
| Empty objects in a reply do not change how a reply is read
|--------------------------------------------------------------------------
|
| Only content stored to be replayed keeps a reply's empty objects. The rest
| of a reply is read as before: a tool call with no arguments (`input: {}`)
| runs, and a stream whose last chunk has an empty delta ends normally.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openrouter.api_key', 'k');
    Http::preventStrayRequests();
});

it('runs an Anthropic tool call with no arguments', function (bool $stream): void {
    $ran = 0;
    $tool = Tool::as('ping')->for('Ping')->using(function () use (&$ran): string {
        $ran++;

        return 'pong';
    });

    $call = '{"type":"tool_use","id":"toolu_1","name":"ping","input":{}}';
    $first = '{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":['.$call.'],"stop_reason":"tool_use","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}';
    $second = '{"id":"msg_2","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[{"type":"text","text":"done"}],"stop_reason":"end_turn","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}';

    if ($stream) {
        $sse = fn (string $events): string => $events;
        Http::fakeSequence()
            ->push($sse(
                "event: message_start\ndata: ".'{"type":"message_start","message":{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[],"stop_reason":null,"stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}}'."\n\n"
                ."event: content_block_start\ndata: ".'{"type":"content_block_start","index":0,"content_block":'.$call.'}'."\n\n"
                ."event: content_block_stop\ndata: ".'{"type":"content_block_stop","index":0}'."\n\n"
                ."event: message_delta\ndata: ".'{"type":"message_delta","delta":{"stop_reason":"tool_use","stop_sequence":null},"usage":{"output_tokens":1}}'."\n\n"
                ."event: message_stop\ndata: ".'{"type":"message_stop"}'."\n\n"
            ), 200, ['Content-Type' => 'text/event-stream'])
            ->push($sse(
                "event: message_start\ndata: ".'{"type":"message_start","message":{"id":"msg_2","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[],"stop_reason":null,"stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}}'."\n\n"
                ."event: content_block_start\ndata: ".'{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}'."\n\n"
                ."event: content_block_delta\ndata: ".'{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"done"}}'."\n\n"
                ."event: content_block_stop\ndata: ".'{"type":"content_block_stop","index":0}'."\n\n"
                ."event: message_delta\ndata: ".'{"type":"message_delta","delta":{"stop_reason":"end_turn","stop_sequence":null},"usage":{"output_tokens":1}}'."\n\n"
                ."event: message_stop\ndata: ".'{"type":"message_stop"}'."\n\n"
            ), 200, ['Content-Type' => 'text/event-stream']);
    } else {
        Http::fakeSequence()->push($first)->push($second);
    }

    $pending = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('Ping.')->withTools([$tool])->withMaxSteps(3);
    $stream ? iterator_to_array($pending->asStream(), false) : $pending->asText();

    $replayed = json_decode((string) Http::recorded()->values()[1][0]->body());
    $assistant = array_values(array_filter($replayed->messages, fn (object $message): bool => $message->role === 'assistant'));

    expect($ran)->toBe(1)
        ->and(json_encode($assistant[0]->content[0]))->toBe($call);
})->with(['send' => false, 'stream' => true]);

it('ends an OpenRouter stream normally when its last chunk has an empty delta', function (): void {
    $chunk = fn (string $json): string => 'data: '.$json."\n\n";
    Http::fake(['*' => Http::response(
        $chunk('{"id":"gen_1","object":"chat.completion.chunk","created":1,"model":"m","choices":[{"index":0,"delta":{"role":"assistant","content":"Hi"},"finish_reason":null}]}')
        .$chunk('{"id":"gen_1","object":"chat.completion.chunk","created":1,"model":"m","choices":[{"index":0,"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}')
        ."data: [DONE]\n\n",
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $events = iterator_to_array(Prism::text()->using('openrouter', 'm')->withPrompt('Hi')->asStream(), false);

    expect(end($events))->toBeInstanceOf(StreamEndEvent::class);
});
