<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The Gemini API pairs a function response with its call by the id the call
 * arrived with. A call without one, and every call on Vertex, pairs by name
 * and order, and goes out without an id.
 */

/**
 * Sends the messages and hands back the bodies of all requests. The first
 * reply calls get_weather once for each id, the second one is text.
 *
 * @param  list<object>  $messages
 * @param  list<?string>  $ids  no call and only the text for an empty list
 * @return array{bodies: list<array<string, mixed>>, messages: list<object>}
 */
function functionCallIdsRun(string $provider, string $path, array $messages, array $ids, bool $gated = false): array
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');

    $reply = fn (array $parts): array => ['candidates' => [['content' => ['role' => 'model', 'parts' => $parts], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];
    $replies = [$reply([['text' => $path === 'structured' ? '{"a":"done"}' : 'done']])];

    if ($ids !== []) {
        array_unshift($replies, $reply(array_map(fn (?string $id, int $city): array => ['functionCall' => [...$id === null ? [] : ['id' => $id], 'name' => 'get_weather', 'args' => ['city' => "city {$city}"]]], $ids, array_keys($ids))));
    }

    $bodies = [];
    // Fakes add up, so each run starts with its own.
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$bodies, &$replies, $path) {
        $bodies[] = json_decode($request->body(), true);
        $data = json_encode(array_shift($replies));

        return Http::response($path === 'stream' ? "data: {$data}\n\n" : $data);
    });

    $tool = Tool::as('get_weather')->for('Get the weather')->withStringParameter('city', 'The city')->using(fn (string $city): string => "Sunny in {$city}");
    $pending = $path === 'structured'
        ? Prism::structured()->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
        : Prism::text();
    $pending = $pending->using($provider, 'm')->withTools([$gated ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withMessages($messages);

    return match ($path) {
        'stream' => ['messages' => StreamedMessages::fromEvents(iterator_to_array($pending->asStream(), false))->all(), 'bodies' => $bodies],
        'structured' => ['messages' => $pending->asStructured()->steps->last()->messages, 'bodies' => $bodies],
        default => ['messages' => $pending->asText()->messages->all(), 'bodies' => $bodies],
    };
}

/** @return array{list<?string>, list<?string>, list<string>} the ids of the calls, those of the results, and the results */
function functionCallIdsOnWire(array $contents): array
{
    $parts = array_merge(...array_column($contents, 'parts'));
    $calls = array_column($parts, 'functionCall');
    $results = array_column($parts, 'functionResponse');
    $id = fn (array $part): ?string => $part['id'] ?? null;

    return [array_map($id, $calls), array_map($id, $results), array_map(fn (array $part): string => json_decode((string) $part['response']['content']), $results)];
}

it('sends the id of every function call back with its result', function (string $path): void {
    $run = functionCallIdsRun('gemini', $path, [new UserMessage('go')], ['n1jz8g1x', 'q7rt2k5w']);

    expect($run['bodies'])->toHaveCount(2)
        ->and(functionCallIdsOnWire($run['bodies'][1]['contents']))->toBe([['n1jz8g1x', 'q7rt2k5w'], ['n1jz8g1x', 'q7rt2k5w'], ['Sunny in city 0', 'Sunny in city 1']]);
})->with(['text', 'structured', 'stream']);

it('sends no id to Vertex, which refuses a request that holds one', function (string $path): void {
    $run = functionCallIdsRun('vertex', $path, [new UserMessage('go')], ['n1jz8g1x', 'q7rt2k5w']);

    expect($run['bodies'])->toHaveCount(2)
        ->and(functionCallIdsOnWire($run['bodies'][1]['contents']))->toBe([[null, null], [null, null], ['Sunny in city 0', 'Sunny in city 1']]);
})->with(['text', 'structured', 'stream']);

it('sends no id for a call that arrived without one', function (string $path, array $given): void {
    $run = functionCallIdsRun('gemini', $path, [new UserMessage('go')], $given);

    expect(functionCallIdsOnWire($run['bodies'][1]['contents']))->toBe([[null, null], [null, null], ['Sunny in city 0', 'Sunny in city 1']]);
})->with(['text', 'structured', 'stream'])->with([
    'none' => [[null, null]],
    'only one' => [['n1jz8g1x', null]],
    'the same for both' => [['n1jz8g1x', 'n1jz8g1x']],
]);

it('sends the id of a call that waited for an approval', function (string $asked, string $resumed, bool $approved): void {
    $messages = [new UserMessage('go')];
    $waits = functionCallIdsRun('gemini', $asked, $messages, ['n1jz8g1x', 'q7rt2k5w'], gated: true)['messages'];
    $stored = $asked === 'stream' ? [...$messages, ...$waits] : $waits;
    $requests = array_merge(...array_map(fn (object $message): array => $message instanceof AssistantMessage ? $message->toolApprovalRequests : [], $stored));
    // The decisions arrive in the other order.
    $decisions = array_map(fn (ToolApprovalRequest $request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, $approved, 'Not now'), array_reverse($requests));
    $run = functionCallIdsRun('gemini', $resumed, [...$stored, new ToolResultMessage([], $decisions)], [], gated: true);

    expect($requests)->toHaveCount(2)
        ->and($run['bodies'])->toHaveCount(1)
        ->and(functionCallIdsOnWire($run['bodies'][0]['contents']))->toBe([
            ['n1jz8g1x', 'q7rt2k5w'],
            ['n1jz8g1x', 'q7rt2k5w'],
            $approved ? ['Sunny in city 0', 'Sunny in city 1'] : ['Not now', 'Not now'],
        ]);
})->with(['text', 'stream'])->with(['text', 'stream'])->with(['approved' => true, 'denied' => false]);

it('sends a stored conversation with the ids that pair its results', function (array $calls, array $results, array $expected): void {
    $run = functionCallIdsRun('gemini', 'text', [
        new UserMessage('go'),
        new AssistantMessage('', array_map(fn (string $id): ToolCall => new ToolCall($id, 'get_weather', ['city' => 'a']), $calls)),
        new ToolResultMessage(array_map(fn (string $id, int $at): ToolResult => new ToolResult($id, 'get_weather', [], "result {$at}"), $results, array_keys($results))),
    ], []);

    expect(functionCallIdsOnWire($run['bodies'][0]['contents']))->toBe($expected);
})->with([
    'ids of Gemini' => [['a1', 'b2'], ['a1', 'b2'], [['a1', 'b2'], ['a1', 'b2'], ['result 0', 'result 1']]],
    'results in another order' => [['a1', 'b2'], ['b2', 'a1'], [['a1', 'b2'], ['a1', 'b2'], ['result 1', 'result 0']]],
    'one call has no result' => [['a1', 'b2'], ['a1'], [['a1', 'b2'], ['a1'], ['result 0']]],
    'results under other ids' => [['a1', 'b2'], ['x', 'y'], [['a1', 'b2'], ['a1', 'b2'], ['result 0', 'result 1']]],
    'the name as the id' => [['get_weather'], ['get_weather'], [[null], [null], ['result 0']]],
    'no id' => [[''], [''], [[null], [null], ['result 0']]],
    'ids Prism made' => [['gm_01KB5V7ZQ8N4XJ2M6T9WCRDFGH'], ['gm_01KB5V7ZQ8N4XJ2M6T9WCRDFGH'], [[null], [null], ['result 0']]],
    'one id for two calls' => [['a1', 'a1'], ['a1', 'a1'], [[null, null], [null, null], ['result 0', 'result 1']]],
    'an id that is no text' => [["\xB1"], ["\xB1"], [[null], [null], ['result 0']]],
    'an id that only starts like one' => [['gm_1'], ['gm_1'], [['gm_1'], ['gm_1'], ['result 0']]],
]);

it('keeps the ids of each step apart', function (): void {
    $step = fn (string $id): array => [
        new AssistantMessage('', [new ToolCall($id, 'get_weather', ['city' => $id])]),
        new ToolResultMessage([new ToolResult($id, 'get_weather', [], "result {$id}")]),
    ];
    $run = functionCallIdsRun('gemini', 'text', [new UserMessage('go'), ...$step('a1'), ...$step('gm_01KB5V7ZQ8N4XJ2M6T9WCRDFGH'), ...$step('c3')], []);

    expect(array_slice(functionCallIdsOnWire($run['bodies'][0]['contents']), 0, 2))->toBe([['a1', null, 'c3'], ['a1', null, 'c3']]);
});

it('pairs a result with a call that stands in a cached prefix', function (string $id, ?string $sent): void {
    $calls = new MessageMap([new AssistantMessage('', [new ToolCall($id, 'get_weather', ['city' => 'a'])])], sendsCallIds: true);
    $results = new MessageMap([new ToolResultMessage([new ToolResult($id, 'get_weather', [], 'found')])], sendsCallIds: true);

    expect(functionCallIdsOnWire($calls()['contents'])[0])->toBe([$sent])
        ->and(functionCallIdsOnWire($results()['contents'])[1])->toBe([$sent]);
})->with([['a1', 'a1'], ['get_weather', null], ['gm_01KB5V7ZQ8N4XJ2M6T9WCRDFGH', null]]);

it('keeps the id 0 of a function call', function (string $path): void {
    $run = functionCallIdsRun('gemini', $path, [new UserMessage('go')], ['0', 'q7rt2k5w']);

    expect(functionCallIdsOnWire($run['bodies'][1]['contents']))->toBe([['0', 'q7rt2k5w'], ['0', 'q7rt2k5w'], ['Sunny in city 0', 'Sunny in city 1']]);
})->with(['text', 'structured', 'stream']);

it('keeps the id 0 that Vertex gives', function (string $path): void {
    $call = collect(functionCallIdsRun('vertex', $path, [new UserMessage('go')], ['0'])['messages'])->whereInstanceOf(AssistantMessage::class)->first()->toolCalls[0];

    expect($call->id)->toBe('0');
})->with(['text', 'structured', 'stream']);
