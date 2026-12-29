<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// OpenAI Responses: a stored conversation can hold a result whose call was cut
// away, and later a call under the same call_id. The earlier result is not the
// answer of that call.

/** The `input` of the one request a stored conversation is sent with. */
function inputOfStoredChat(string $way, array $messages, array $options): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $item = ['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"a":"b"}', 'annotations' => []]]];
    $whole = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2], 'output' => [$item]];
    $line = fn (array $data): string => "event: {$data['type']}\ndata: ".json_encode($data)."\n\n";
    $body = $way !== 'stream' ? json_encode($whole) : implode('', array_map($line, [
        ['type' => 'response.created', 'response' => [...$whole, 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => '{"a":"b"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ['type' => 'response.completed', 'response' => $whole],
    ]));
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body, 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json'])]);
    $look = Tool::as('look')->for('t')->withStringParameter('q', 'q')->using(fn (string $q): string => 'x');
    $request = $way === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text();
    $request->using('openai', 'gpt-4o')->withTools([$look])->withMaxSteps(2)->withMessages($messages)->withProviderOptions($options);
    match ($way) {
        'text' => $request->asText(),
        'structured' => $request->asStructured(),
        'stream' => iterator_to_array($request->asStream(), false),
    };
    Http::assertSentCount(1);

    return Http::recorded()[0][0]->data()['input'];
}

/** @return list<list<string>> the calls and results of a request, in order */
function callsAndResults(array $input): array
{
    return array_values(array_filter(array_map(fn (array $item): ?array => match ($item['type'] ?? null) {
        'function_call' => ['call', $item['id'], $item['call_id']],
        'function_call_output' => ['result', $item['call_id'], $item['output']],
        default => null,
    }, $input)));
}

function storedLook(string $id, string $callId): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall($id, 'look', ['q' => $id], $callId)]);
}

function storedLookResult(string $id, string $callId, string $text): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, 'look', ['q' => $id], $text, $callId)]);
}

/** @param  list<Message>  $later */
function chatWithEarlierResult(array $later, bool $otherCallFirst): array
{
    return [
        new UserMessage('go'),
        ...($otherCallFirst ? [storedLook('fc_0', 'call_0'), storedLookResult('fc_0', 'call_0', 'zero')] : []),
        storedLookResult('fc_1', 'call_1', 'old'),
        new UserMessage('and now'),
        ...$later,
        new UserMessage('next'),
    ];
}

dataset('ways to send a stored chat', ['text', 'structured', 'stream']);
dataset('where the earlier result stands', ['before any call' => [false], 'after another call and its result' => [true]]);
dataset('the response it goes on from', ['none' => [[]], 'one the app names' => [['previous_response_id' => 'resp_app']]]);

it('does not send an earlier result under the id of a later call that has none', function (string $way, bool $otherCallFirst): void {
    $input = inputOfStoredChat($way, chatWithEarlierResult([storedLook('fc_2', 'call_1')], $otherCallFirst), []);

    expect(callsAndResults($input))->toBe([
        ...($otherCallFirst ? [['call', 'fc_0', 'call_0'], ['result', 'call_0', 'zero']] : []),
        ['call', 'fc_2', 'call_1'],
    ]);
})->with('ways to send a stored chat')->with('where the earlier result stands');

it('sends such a result when the request goes on from a stored response, which can hold its call', function (string $way, bool $otherCallFirst): void {
    $input = inputOfStoredChat($way, chatWithEarlierResult([storedLook('fc_2', 'call_1')], $otherCallFirst), ['previous_response_id' => 'resp_app']);

    expect(callsAndResults($input))->toBe([
        ...($otherCallFirst ? [['call', 'fc_0', 'call_0'], ['result', 'call_0', 'zero']] : []),
        ['result', 'call_1', 'old'],
        ['call', 'fc_2', 'call_1'],
    ]);
})->with('ways to send a stored chat')->with('where the earlier result stands');

it('sends an earlier result and a later call that has its own', function (string $way, bool $otherCallFirst, array $options): void {
    $input = inputOfStoredChat($way, chatWithEarlierResult([storedLook('fc_2', 'call_1'), storedLookResult('fc_2', 'call_1', 'new')], $otherCallFirst), $options);

    expect(callsAndResults($input))->toBe([
        ...($otherCallFirst ? [['call', 'fc_0', 'call_0'], ['result', 'call_0', 'zero']] : []),
        ['result', 'call_1', 'old'],
        ['call', 'fc_2', 'call_1'],
        ['result', 'call_1', 'new'],
    ]);
})->with('ways to send a stored chat')->with('where the earlier result stands')->with('the response it goes on from');

it('sends an earlier result only when each of two later calls under its id has its own', function (string $way, bool $answered): void {
    $input = inputOfStoredChat($way, chatWithEarlierResult([
        storedLook('fc_2', 'call_1'), storedLookResult('fc_2', 'call_1', 'new'),
        storedLook('fc_3', 'call_1'), ...($answered ? [storedLookResult('fc_3', 'call_1', 'newer')] : []),
    ], false), []);

    expect(callsAndResults($input))->toBe([
        ...($answered ? [['result', 'call_1', 'old']] : []),
        ['call', 'fc_2', 'call_1'],
        ['result', 'call_1', 'new'],
        ['call', 'fc_3', 'call_1'],
        ...($answered ? [['result', 'call_1', 'newer']] : []),
    ]);
})->with('ways to send a stored chat')->with(['both answered' => [true], 'the second open' => [false]]);

it('sends a chat without such a result as it is stored', function (string $way, bool $open): void {
    $input = inputOfStoredChat($way, [
        new UserMessage('go'), storedLook('fc_1', 'call_1'), storedLookResult('fc_1', 'call_1', 'one'),
        storedLook('fc_2', 'call_1'), ...($open ? [] : [storedLookResult('fc_2', 'call_1', 'two')]), new UserMessage('next'),
    ], []);
    $said = fn (string $text): array => ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => $text]]];
    $call = fn (string $id): array => ['id' => $id, 'call_id' => 'call_1', 'type' => 'function_call', 'name' => 'look', 'arguments' => '{"q":"'.$id.'"}'];
    $result = fn (string $text): array => ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => $text];

    expect(json_encode($input))->toBe(json_encode([$said('go'), $call('fc_1'), $result('one'), $call('fc_2'), ...($open ? [] : [$result('two')]), $said('next')]));
})->with('ways to send a stored chat')->with(['every call answered' => [false], 'the last call open' => [true]]);
