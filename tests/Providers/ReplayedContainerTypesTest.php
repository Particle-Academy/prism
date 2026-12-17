<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/*
|--------------------------------------------------------------------------
| A replayed reply keeps the container types it arrived with
|--------------------------------------------------------------------------
|
| Content a provider returned and Prism replays (Anthropic content blocks,
| OpenAI Responses output items) goes back as it came: an empty object stays
| `{}`, an empty list stays `[]`, and nothing that was a list becomes an
| object. A thinking block's signature and a tool call's input are sent byte
| for byte. Checked in the step-2 body of one run, for text, structured and
| stream.
|
*/

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    Http::preventStrayRequests();
});

/** The step-1 content blocks, as Anthropic sends them: empty objects and empty lists both. */
const CONTAINER_ANTHROPIC_CONTENT = '['
    .'{"type":"thinking","thinking":"Look.","signature":"sig/AbC+1=="},'
    .'{"type":"text","text":"See.","citations":[{"type":"web_search_result_location","url":"u","title":"t","encrypted_index":"e","cited_text":"c","extra":{}}]},'
    .'{"type":"text","text":"Plain.","citations":[]},'
    .'{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{"query":"q"}},'
    .'{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[{"type":"web_search_result","url":"u","title":"t","encrypted_content":"e","meta":{}}]},'
    .'{"type":"mcp_tool_use","id":"mcptoolu_1","name":"m","server_name":"s","input":{}},'
    .'{"type":"mcp_tool_result","tool_use_id":"mcptoolu_1","is_error":false,"content":[{"type":"text","text":"r","meta":{}},{"type":"text","text":"","meta":{"k":[],"o":{}}}]},'
    .'{"type":"mcp_tool_use","id":"mcptoolu_2","name":"m","server_name":"s","input":{"a":[]}},'
    .'{"type":"mcp_tool_result","tool_use_id":"mcptoolu_2","is_error":false,"content":[]},'
    .'{"type":"tool_use","id":"toolu_1","name":"search","input":{"q":"x","o":{},"l":[]}}'
    .']';

function containerAnthropicReply(string $content, string $stop): string
{
    return '{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":'.$content
        .',"stop_reason":"'.$stop.'","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}';
}

/** The reply as Anthropic streams it: each block whole in its start event, input as JSON deltas. */
function containerAnthropicSse(string $content, string $stop): string
{
    $events = ['event: message_start'."\n".'data: {"type":"message_start","message":{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[],"stop_reason":null,"stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1}}}'];

    foreach (json_decode($content) as $index => $block) {
        if (in_array($block->type, ['tool_use', 'server_tool_use', 'mcp_tool_use'], true)) {
            $input = json_encode($block->input);
            $block->input = new \stdClass;
            $events[] = 'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => $block]);
            $events[] = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]]);
        } elseif ($block->type === 'thinking') {
            $events[] = 'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]);
            $events[] = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'thinking_delta', 'thinking' => $block->thinking]]);
            $events[] = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => $block->signature]]);
        } elseif ($block->type === 'text') {
            $events[] = 'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'text', 'text' => '', 'citations' => []]]);
            foreach ($block->citations ?? [] as $citation) {
                $events[] = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'citations_delta', 'citation' => $citation]]);
            }
            $events[] = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block->text]]);
        } else {
            $events[] = 'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => $block]);
        }
        $events[] = 'event: content_block_stop'."\n".'data: {"type":"content_block_stop","index":'.$index.'}';
    }

    $events[] = 'event: message_delta'."\n".'data: {"type":"message_delta","delta":{"stop_reason":"'.$stop.'","stop_sequence":null},"usage":{"output_tokens":1}}';
    $events[] = 'event: message_stop'."\n".'data: {"type":"message_stop"}';

    return implode("\n\n", $events)."\n\n";
}

/** A JSON text as objects and lists, re-encoded: equal only when every container type is. */
function containerShape(mixed $json): string
{
    return (string) json_encode(is_string($json) ? json_decode($json) : $json, JSON_UNESCAPED_SLASHES);
}

it('replays Anthropic content blocks with the container types they arrived with', function (string $mode): void {
    $final = $mode === 'structured' ? '{"answer":"done"}' : 'done';
    $sequence = Http::fakeSequence();

    if ($mode === 'stream') {
        $sequence->push(containerAnthropicSse(CONTAINER_ANTHROPIC_CONTENT, 'tool_use'), 200, ['Content-Type' => 'text/event-stream'])
            ->push(containerAnthropicSse('[{"type":"text","text":"done"}]', 'end_turn'), 200, ['Content-Type' => 'text/event-stream']);
    } else {
        $sequence->push(containerAnthropicReply(CONTAINER_ANTHROPIC_CONTENT, 'tool_use'))
            ->push(containerAnthropicReply('[{"type":"text","text":'.json_encode($final).'}]', 'end_turn'));
    }

    $tool = Tool::as('search')->for('Search')->withStringParameter('q', 'Query')->using(fn (string $q): string => 'found');
    $pending = $mode === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('answer', 'a')], ['answer']))
        : Prism::text();
    $pending = $pending->using('anthropic', 'claude-sonnet-5-5')->withPrompt('Find it.')->withTools([$tool])->withMaxSteps(3);

    match ($mode) {
        'stream' => iterator_to_array($pending->asStream(), false),
        'structured' => $pending->asStructured(),
        default => $pending->asText(),
    };

    $calls = Http::recorded()->values();
    expect($calls)->toHaveCount(2);
    $body = json_decode((string) $calls[1][0]->body());
    $assistant = array_values(array_filter($body->messages, fn (object $message): bool => $message->role === 'assistant'));

    expect($assistant)->toHaveCount(1)
        ->and(containerShape($assistant[0]->content))->toBe(containerShape(CONTAINER_ANTHROPIC_CONTENT));
})->with(['text', 'structured', 'stream']);

/** The step-1 output items, as the OpenAI Responses API sends them. */
const CONTAINER_OPENAI_OUTPUT = '['
    .'{"type":"reasoning","id":"rs_1","summary":[{"type":"summary_text","text":"s","meta":{}}],"encrypted_content":"enc"},'
    .'{"type":"message","id":"msg_1","role":"assistant","status":"completed","content":[{"type":"output_text","text":"Looking.","annotations":[{"type":"url_citation","url":"u","title":"t","start_index":0,"end_index":1,"extra":{}}],"logprobs":[]}]},'
    .'{"type":"function_call","id":"fc_1","call_id":"call_1","name":"lookup","arguments":"{\"q\":{}}","status":"completed"}'
    .']';

function containerOpenAIReply(string $output): string
{
    return '{"id":"resp_1","object":"response","created_at":1,"status":"completed","model":"gpt-5.5","output":'.$output
        .',"usage":{"input_tokens":1,"output_tokens":1,"total_tokens":2}}';
}

/** The reply as the Responses API streams it: each item whole in its done event. */
function containerOpenAISse(string $output): string
{
    $events = [['type' => 'response.created', 'response' => ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'in_progress', 'model' => 'gpt-5.5', 'output' => []]]];

    foreach (json_decode($output) as $index => $item) {
        if ($item->type === 'function_call') {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...(array) $item, 'arguments' => '', 'status' => 'in_progress']];
            $events[] = ['type' => 'response.function_call_arguments.delta', 'output_index' => $index, 'item_id' => $item->id, 'delta' => $item->arguments];
            $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item->id, 'arguments' => $item->arguments];
        } elseif ($item->type === 'message') {
            foreach ($item->content as $part) {
                $events[] = ['type' => 'response.output_text.delta', 'output_index' => $index, 'item_id' => $item->id, 'content_index' => 0, 'delta' => $part->text];
            }
        }
        $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
    }

    $events[] = ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-5.5', 'output' => json_decode($output), 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]]];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\n".'data: '.json_encode($event)."\n\n", $events));
}

it('replays OpenAI Responses output items with the container types they arrived with', function (string $mode): void {
    $final = $mode === 'structured' ? '{"answer":"done"}' : 'done';
    $second = '[{"type":"message","id":"msg_2","role":"assistant","status":"completed","content":[{"type":"output_text","text":'.json_encode($final).',"annotations":[]}]}]';
    $mode === 'stream'
        ? Http::fakeSequence()
            ->push(containerOpenAISse(CONTAINER_OPENAI_OUTPUT), 200, ['Content-Type' => 'text/event-stream'])
            ->push(containerOpenAISse($second), 200, ['Content-Type' => 'text/event-stream'])
        : Http::fakeSequence()
            ->push(containerOpenAIReply(CONTAINER_OPENAI_OUTPUT))
            ->push(containerOpenAIReply($second));

    $tool = Tool::as('lookup')->for('Look up')->withStringParameter('q', 'Query', required: false)->using(fn (mixed $q = null): string => 'found');
    $pending = $mode === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('answer', 'a')], ['answer']))
        : Prism::text();
    $pending = $pending->using('openai', 'gpt-5.5')->withPrompt('Find it.')->withTools([$tool])->withMaxSteps(3);

    match ($mode) {
        'stream' => iterator_to_array($pending->asStream(), false),
        'structured' => $pending->asStructured(),
        default => $pending->asText(),
    };

    $calls = Http::recorded()->values();
    expect($calls)->toHaveCount(2);
    $input = json_decode((string) $calls[1][0]->body())->input;
    $replayed = array_values(array_filter($input, fn (object $item): bool => in_array($item->type ?? null, ['reasoning', 'message', 'function_call'], true)));

    expect(containerShape($replayed))->toBe(containerShape(CONTAINER_OPENAI_OUTPUT));
})->with(['text', 'structured', 'stream']);

it('replays OpenRouter reasoning details with the container types they arrived with', function (): void {
    config()->set('prism.providers.openrouter.api_key', 'k');
    $details = '[{"type":"reasoning.text","text":"t","signature":"s","format":"anthropic-claude-v1","index":0,"meta":{},"list":[]}]';
    $reply = fn (string $message, string $finish): string => '{"id":"gen_1","object":"chat.completion","created":1,"model":"anthropic/claude-sonnet-5-5","choices":[{"index":0,"message":'.$message.',"finish_reason":"'.$finish.'"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}';
    Http::fakeSequence()
        ->push($reply('{"role":"assistant","content":"","reasoning":"t","reasoning_details":'.$details.',"tool_calls":[{"id":"call_1","type":"function","function":{"name":"lookup","arguments":"{}"}}]}', 'tool_calls'))
        ->push($reply('{"role":"assistant","content":"done"}', 'stop'));

    $tool = Tool::as('lookup')->for('Look up')->withStringParameter('q', 'Query', required: false)->using(fn (mixed $q = null): string => 'found');
    Prism::text()->using('openrouter', 'anthropic/claude-sonnet-5-5')->withPrompt('Find it.')->withTools([$tool])->withMaxSteps(3)->asText();

    $calls = Http::recorded()->values();
    expect($calls)->toHaveCount(2);
    $assistant = array_values(array_filter(json_decode((string) $calls[1][0]->body())->messages, fn (object $message): bool => $message->role === 'assistant'));

    expect($assistant)->toHaveCount(1)
        ->and(containerShape($assistant[0]->reasoning_details))->toBe(containerShape($details));
});
