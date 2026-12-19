<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ProviderToolEvent;
use Prism\Prism\ValueObjects\ProviderToolCall;

/*
|--------------------------------------------------------------------------
| A provider tool call keeps an empty object as an object
|--------------------------------------------------------------------------
|
| The reply carries `{}` and `[]` as different values. A ProviderToolCall
| built from the reply keeps that difference in `data` and in toArray(),
| so a stored call reads back as it came. Populated objects stay arrays,
| so `$call->data['input']['query']` keeps working.
|
*/

function ptcAnthropicReply(string $input): string
{
    return '{"id":"msg_1","type":"message","role":"assistant","model":"claude-opus-5-5","content":['
        .'{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":'.$input.'},'
        .'{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[]},'
        .'{"type":"text","text":"{\"value\":\"ok\"}"}],'
        .'"stop_reason":"end_turn","usage":{"input_tokens":1,"output_tokens":1}}';
}

function ptcOpenAiItem(string $action): string
{
    return '{"id":"ws_1","type":"web_search_call","status":"completed","action":'.$action.'}';
}

function ptcOpenAiReply(string $action): string
{
    return '{"id":"resp_1","object":"response","status":"completed","model":"gpt-5","output":['
        .ptcOpenAiItem($action).','
        .'{"id":"msg_1","type":"message","status":"completed","role":"assistant","content":[{"type":"output_text","annotations":[],"text":"ok"}]}],'
        .'"usage":{"input_tokens":1,"output_tokens":1,"total_tokens":2}}';
}

/** @return array<int, ProviderToolCall> */
function ptcNonStreamed(string $provider, string $mode, string $value): array
{
    Http::preventStrayRequests();

    if ($provider === 'anthropic') {
        Http::fake(['api.anthropic.com/*' => Http::response(ptcAnthropicReply($value), 200, ['Content-Type' => 'application/json'])]);
    } else {
        Http::fake(['api.openai.com/*' => Http::response(ptcOpenAiReply($value), 200, ['Content-Type' => 'application/json'])]);
    }

    $model = $provider === 'anthropic' ? 'claude-opus-5-5' : 'gpt-5';

    if ($mode === 'structured') {
        $response = Prism::structured()->using($provider, $model)
            ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']))
            ->withPrompt('q')
            ->asStructured();

        return $response->steps[0]->providerToolCalls;
    }

    return Prism::text()->using($provider, $model)->withPrompt('q')->asText()->steps[0]->providerToolCalls;
}

/** @return array<int, ProviderToolEvent> */
function ptcStreamed(string $provider, string $value): array
{
    if ($provider === 'anthropic') {
        $events = [
            '{"type":"message_start","message":{"id":"msg_1","model":"claude-opus-5-5","usage":{"input_tokens":1,"output_tokens":0}}}',
            '{"type":"content_block_start","index":0,"content_block":{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{}}}',
            '{"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":'.json_encode($value).'}}',
            '{"type":"content_block_stop","index":0}',
            '{"type":"content_block_start","index":1,"content_block":{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":{"type":"web_search_tool_result_error","error_code":"unavailable","details":{}}}}',
            '{"type":"content_block_stop","index":1}',
            '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":1}}',
            '{"type":"message_stop"}',
        ];
        $sse = implode('', array_map(fn (string $event): string => 'event: '.json_decode($event, true)['type']."\ndata: ".$event."\n\n", $events));
        $url = 'api.anthropic.com/*';
        $model = 'claude-opus-5-5';
    } else {
        $events = [
            '{"type":"response.created","response":{"id":"resp_1","model":"gpt-5","status":"in_progress","output":[]}}',
            '{"type":"response.output_item.done","output_index":0,"item":'.ptcOpenAiItem($value).'}',
            '{"type":"response.completed","response":{"id":"resp_1","model":"gpt-5","status":"completed","output":['.ptcOpenAiItem($value).'],"usage":{"input_tokens":1,"output_tokens":1,"total_tokens":2}}}',
        ];
        $sse = implode('', array_map(fn (string $event): string => 'event: '.json_decode($event, true)['type']."\ndata: ".$event."\n\n", $events));
        $url = 'api.openai.com/*';
        $model = 'gpt-5';
    }

    Http::preventStrayRequests();
    Http::fake([$url => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

    $seen = [];
    foreach (Prism::text()->using($provider, $model)->withPrompt('q')->asStream() as $event) {
        if ($event instanceof ProviderToolEvent) {
            $seen[] = $event;
        }
    }

    return $seen;
}

it('keeps an empty object in a provider tool call read from a reply', function (string $provider, string $mode): void {
    $field = $provider === 'anthropic' ? 'input' : 'action';
    $calls = ptcNonStreamed($provider, $mode, '{}');

    expect($calls)->not->toBe([])
        ->and(json_encode($calls[0]->data[$field]))->toBe('{}')
        ->and(json_encode($calls[0]->toArray()['data']->{$field}))->toBe('{}');
})->with([
    'anthropic text' => ['anthropic', 'text'],
    'anthropic structured' => ['anthropic', 'structured'],
    'openai text' => ['openai', 'text'],
]);

it('keeps an empty list in a provider tool call as a list', function (): void {
    $calls = ptcNonStreamed('anthropic', 'text', '{"query":"x"}');
    $result = array_values(array_filter($calls, fn (ProviderToolCall $call): bool => $call->status === 'result_received'));

    expect(json_encode($result[0]->data['content']))->toBe('[]')
        ->and(json_encode($result[0]->toArray()['data']->content))->toBe('[]');
});

it('reads a populated provider tool call as arrays, as before', function (string $provider): void {
    $field = $provider === 'anthropic' ? 'input' : 'action';
    $value = $provider === 'anthropic' ? '{"query":"x","filter":{"site":"a"}}' : '{"type":"search","query":"x","filter":{"site":"a"}}';
    $calls = ptcNonStreamed($provider, 'text', $value);

    expect($calls[0]->data[$field])->toBeArray()
        ->and($calls[0]->data[$field]['query'])->toBe('x')
        ->and($calls[0]->data[$field]['filter']['site'])->toBe('a')
        ->and(isset($calls[0]->data[$field]['missing']))->toBeFalse()
        ->and($calls[0]->toArray()['data']->{$field})->toBeArray()
        ->and(json_encode($calls[0]->toArray()))->toContain('"query":"x"');
})->with(['anthropic', 'openai']);

it('keeps an empty object in a streamed provider tool event', function (string $provider): void {
    $events = ptcStreamed($provider, '{}');

    if ($provider === 'anthropic') {
        $started = array_values(array_filter($events, fn (ProviderToolEvent $event): bool => $event->status === 'started'));
        $result = array_values(array_filter($events, fn (ProviderToolEvent $event): bool => $event->status === 'result_received'));

        expect(json_encode($started[0]->data['input']))->toBe('{}')
            ->and(json_encode($result[0]->data['content']['details']))->toBe('{}');

        return;
    }

    expect(json_encode($events[0]->data['action']))->toBe('{}');
})->with(['anthropic', 'openai']);
