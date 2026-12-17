<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use stdClass;

/*
|--------------------------------------------------------------------------
| Stored provider tool calls replayed to Anthropic
|--------------------------------------------------------------------------
|
| A row with no `content_blocks` is replayed from `provider_tool_calls` and
| `provider_tool_results`. Each entry may be an array or a ProviderToolCall
| (a Text response stores the value objects there). A `*_use` block always
| goes out with `input` as a JSON object. Judged on the bytes sent.
|
*/

const REPLAY_MODEL = 'claude-opus-5-5';

function ptrReply(string $input = '{}'): string
{
    return '{"id":"msg_1","type":"message","role":"assistant","model":"'.REPLAY_MODEL.'","content":['
        .'{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":'.$input.'},'
        .'{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[]},'
        .'{"type":"text","text":"ok"}],'
        .'"stop_reason":"end_turn","usage":{"input_tokens":1,"output_tokens":1}}';
}

function ptrFake(int $replies = 1): void
{
    $sequence = Http::sequence();

    for ($i = 0; $i < $replies; $i++) {
        $sequence->push(ptrReply(), 200, ['Content-Type' => 'application/json']);
    }

    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => $sequence]);
}

/** The assistant turn of request $index, re-encoded from the bytes sent. */
function ptrSentAssistant(int $index = 0): string
{
    $body = json_decode((string) Http::recorded()->values()[$index][0]->body(), false);
    $assistant = array_values(array_filter($body->messages, fn (object $message): bool => $message->role === 'assistant'));

    return json_encode($assistant[0]->content, JSON_UNESCAPED_SLASHES);
}

function ptrSend(AssistantMessage $assistant): void
{
    Prism::text()->using('anthropic', REPLAY_MODEL)
        ->withMessages([new UserMessage('q'), $assistant, new UserMessage('next')])
        ->asText();
}

const PTR_USE_EMPTY = '{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{}}';
const PTR_RESULT = '{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[]}';

it('sends a stored provider tool input as a JSON object, whatever form it was stored in', function (mixed $input, string $wire): void {
    ptrFake();

    ptrSend(new AssistantMessage('ok', additionalContent: [
        'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => $input]],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'url' => 'https://a.example', 'title' => 'a']]]],
    ]));

    expect(ptrSentAssistant())->toContain('{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":'.$wire.'}');
})->with([
    'text []' => ['[]', '{}'],
    'text {}' => ['{}', '{}'],
    'empty list' => [[], '{}'],
    'empty object' => [new stdClass, '{}'],
    'populated array' => [['query' => 'x', 'f' => new stdClass, 'l' => []], '{"query":"x","f":{},"l":[]}'],
    'populated text' => ['{"query":"x","f":{},"l":[]}', '{"query":"x","f":{},"l":[]}'],
]);

it('keeps an empty result list on a stored provider tool result', function (): void {
    ptrFake();

    ptrSend(new AssistantMessage('ok', additionalContent: [
        'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}']],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
    ]));

    expect(ptrSentAssistant())->toBe('[{"type":"text","text":"ok"},{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{"query":"x"}},'.PTR_RESULT.']');
});

it('replays a stored thread that holds ProviderToolCall objects', function (): void {
    ptrFake(2);

    $first = Prism::text()->using('anthropic', REPLAY_MODEL)->withPrompt('q')->asText();

    Prism::text()->using('anthropic', REPLAY_MODEL)
        ->withMessages([...$first->messages, new UserMessage('next')])
        ->asText();

    Http::assertSentCount(2);
    expect(ptrSentAssistant(1))->toBe('['.PTR_USE_EMPTY.','.PTR_RESULT.',{"type":"text","text":"ok"}]');
});

it('replays ProviderToolCall objects on a row with no content blocks', function (): void {
    ptrFake(2);

    $first = Prism::text()->using('anthropic', REPLAY_MODEL)->withPrompt('q')->asText();

    ptrSend(new AssistantMessage('ok', additionalContent: ['provider_tool_calls' => $first->steps[0]->providerToolCalls]));

    Http::assertSentCount(2);
    expect(ptrSentAssistant(1))->toBe('[{"type":"text","text":"ok"},'.PTR_USE_EMPTY.','.PTR_RESULT.']');
});

it('replays a ProviderToolCall restored with its input as an empty list', function (): void {
    ptrFake();

    ptrSend(new AssistantMessage('ok', additionalContent: [
        'provider_tool_calls' => [
            new ProviderToolCall('srvtoolu_1', 'web_search', 'completed', ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []]),
            new ProviderToolCall('srvtoolu_1', 'web_search_tool_result', 'result_received', ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]),
        ],
    ]));

    expect(ptrSentAssistant())->toBe('[{"type":"text","text":"ok"},'.PTR_USE_EMPTY.','.PTR_RESULT.']');
});

it('sends a result once when it is stored both as an object and as a result row', function (): void {
    ptrFake();

    ptrSend(new AssistantMessage('ok', additionalContent: [
        'provider_tool_calls' => [
            new ProviderToolCall('srvtoolu_1', 'web_search', 'completed', ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => new stdClass]),
            new ProviderToolCall('srvtoolu_1', 'web_search_tool_result', 'result_received', ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]),
        ],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
    ]));

    expect(ptrSentAssistant())->toBe('[{"type":"text","text":"ok"},'.PTR_USE_EMPTY.','.PTR_RESULT.']');
});
