<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * Each tool call is decided by its own approval, so an approval must tell a
 * step's calls apart. A step whose approval requests repeat a call id or an
 * approval id is denied: no gated call in it runs, whatever was decided. A
 * step whose call ids repeat is sent with the repeated ids renamed, each
 * result with its own call (the shared wire-id rule), and is refused with
 * `duplicate_tool_call_id` only where its results cannot be paired; an empty
 * id is refused with `invalid_tool_call_id`. A result naming no call of the
 * step it follows is sent under its own id and runs nothing. Gemini sends no
 * ids on most calls: two calls of one function in a step get distinct ids.
 *
 * Driven through Prism::text(), Prism::structured() and asStream() over faked
 * HTTP, offline.
 */

const G392_REASON = 'Tool call was not run because another call in this step has the same id';

function repeatedIdApprovalGeminiTwoCalls(): array
{
    return [
        'candidates' => [[
            'content' => [
                'parts' => [
                    ['functionCall' => ['name' => 'weather', 'args' => ['city' => 'Paris']]],
                    ['functionCall' => ['name' => 'weather', 'args' => ['city' => 'Rome']]],
                ],
                'role' => 'model',
            ],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        'modelVersion' => 'test-model',
    ];
}

function repeatedIdApprovalGeminiText(string $text): array
{
    return [
        'candidates' => [[
            'content' => ['parts' => [['text' => $text]], 'role' => 'model'],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        'modelVersion' => 'test-model',
    ];
}

function repeatedIdApprovalResponsesTwoCalls(string $firstId, string $secondId): array
{
    return [
        'id' => 'resp_repeatedIdApproval',
        'object' => 'response',
        'created_at' => 1,
        'status' => 'completed',
        'model' => 'test-model',
        'output' => [
            ['id' => $firstId, 'type' => 'function_call', 'status' => 'completed', 'call_id' => $firstId, 'name' => 'weather', 'arguments' => '{"city":"Paris"}'],
            ['id' => $secondId, 'type' => 'function_call', 'status' => 'completed', 'call_id' => $secondId, 'name' => 'weather', 'arguments' => '{"city":"Rome"}'],
        ],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

function repeatedIdApprovalResponsesText(string $text): array
{
    return [
        'id' => 'resp_repeatedIdApproval_final',
        'object' => 'response',
        'created_at' => 1,
        'status' => 'completed',
        'model' => 'test-model',
        'output' => [['id' => 'msg_repeatedIdApproval', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

/**
 * @param  list<string>  $ran
 */
function repeatedIdApprovalTool(array &$ran): \Prism\Prism\Tool
{
    return Tool::as('weather')->for('Weather for a city')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        })
        ->requiresApproval();
}

/**
 * A refusal of the replay checks: its code, and nothing sent.
 *
 * @param  callable(): mixed  $send
 */
function repeatedIdApprovalRefused(callable $send, string $code): void
{
    $before = count(Http::recorded());

    try {
        $result = $send();

        if ($result instanceof Generator) {
            iterator_to_array($result, false);
        }
    } catch (PrismException $e) {
        expect($e->code())->toBe($code)
            ->and(Http::recorded())->toHaveCount($before);

        return;
    }

    throw new RuntimeException("Expected a refusal with {$code}; the request was sent.");
}

/**
 * A step the shared wire-id rule makes sendable: its repeated ids are sent
 * renamed, each result with its own call, so no refusal; the caller then
 * checks what ran.
 *
 * @param  callable(): mixed  $send
 */
function repeatedIdApprovalSent(callable $send): void
{
    $before = count(Http::recorded());
    $result = $send();

    if ($result instanceof Generator) {
        iterator_to_array($result, false);
    }

    expect(count(Http::recorded()))->toBeGreaterThan($before);
}

function repeatedIdApprovalSchema(): ObjectSchema
{
    return new ObjectSchema('answer', 'The answer', [new StringSchema('answer', 'The answer')], ['answer']);
}

/**
 * @param  list<bool>  $decisions  one per approval request, in order
 * @param  list<ToolApprovalRequest>  $requests
 */
function repeatedIdApprovalDecisions(array $requests, array $decisions): ToolResultMessage
{
    return new ToolResultMessage([], array_map(
        fn (ToolApprovalRequest $request, bool $approved): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, $approved),
        $requests,
        $decisions,
    ));
}

/**
 * The result each call received on resume, by city, read from the tool
 * result message the resume added to the conversation.
 *
 * @param  array<int, mixed>  $messages
 * @return array<string, string>
 */
function repeatedIdApprovalResultsByCity(array $messages): array
{
    $out = [];

    foreach ($messages as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $out[(string) ($result->args['city'] ?? '?')] = (string) $result->result;
            }
        }
    }

    ksort($out);

    return $out;
}

dataset('repeatedIdApproval mixed decisions', [
    'deny the first, approve the second' => [[false, true]],
    'approve the first, deny the second' => [[true, false]],
    'approve both' => [[true, true]],
]);

beforeEach(function (): void {
    config()->set('prism.providers.gemini.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_key', 'not-a-key');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
});

it('decides each call of a Gemini text step by its own approval: two calls of one function get distinct ids', function (array $decisions): void {
    Http::fakeSequence()->push(repeatedIdApprovalGeminiTwoCalls())->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];

    $response = Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withPrompt('Weather in Paris and Rome')->asText();

    $step = $response->steps->last();

    expect($ran)->toBe([])
        ->and(array_map(fn (ToolCall $call): string => $call->id, $step->toolCalls))->toBe(['weather', 'weather#2'])
        ->and($step->toolApprovalRequests)->toHaveCount(2);

    Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([...$response->messages, repeatedIdApprovalDecisions($step->toolApprovalRequests, $decisions)])
        ->asText();

    expect($ran)->toBe(array_values(array_filter(['Paris', 'Rome'], fn (string $city, int $i): bool => $decisions[$i], ARRAY_FILTER_USE_BOTH)));
})->with('repeatedIdApproval mixed decisions');

it('decides each call of a Gemini structured step by its own approval', function (array $decisions): void {
    Http::fakeSequence()->push(repeatedIdApprovalGeminiTwoCalls())->whenEmpty(Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];

    $response = Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withPrompt('Weather in Paris and Rome')->asStructured();

    $step = $response->steps->last();

    expect($ran)->toBe([])
        ->and($step->toolApprovalRequests)->toHaveCount(2);

    Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([...$step->messages, repeatedIdApprovalDecisions($step->toolApprovalRequests, $decisions)])
        ->asStructured();

    expect($ran)->toBe(array_values(array_filter(['Paris', 'Rome'], fn (string $city, int $i): bool => $decisions[$i], ARRAY_FILTER_USE_BOTH)));
})->with('repeatedIdApproval mixed decisions');

it('answers a streamed resume whose two calls share one id, whatever was decided, and runs nothing', function (array $decisions): void {
    Http::fake(['*' => Http::response("data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"Done.\"}],\"role\":\"model\"},\"finishReason\":\"STOP\"}],\"usageMetadata\":{\"promptTokenCount\":1,\"candidatesTokenCount\":1,\"totalTokenCount\":2},\"modelVersion\":\"test-model\"}\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];
    $paris = new ToolCall('weather', 'weather', ['city' => 'Paris']);
    $rome = new ToolCall('weather', 'weather', ['city' => 'Rome']);
    $requests = [
        new ToolApprovalRequest('apr_paris', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_rome', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ];

    repeatedIdApprovalSent(fn (): Generator => Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([
            new UserMessage('Weather in Paris and Rome'),
            new AssistantMessage('', [$paris, $rome], [], $requests),
            repeatedIdApprovalDecisions($requests, $decisions),
        ])->asStream());

    expect($ran)->toBe([]);
})->with('repeatedIdApproval mixed decisions');

it('runs no gated call when two approval requests name one call id', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    $paris = new ToolCall('weather', 'weather', ['city' => 'Paris']);
    $requests = [
        new ToolApprovalRequest('apr_one', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_two', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ];

    $resumed = Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([
            new UserMessage('Weather in Paris'),
            new AssistantMessage('', [$paris], [], $requests),
            repeatedIdApprovalDecisions($requests, [false, true]),
        ])->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalResultsByCity($resumed->steps->first()->messages))->toBe(['Paris' => G392_REASON]);
});

it('runs nothing of a repeated-id step, approved, or of a later turn over it', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    $paris = new ToolCall('weather', 'weather', ['city' => 'Paris']);
    $rome = new ToolCall('weather', 'weather', ['city' => 'Rome']);
    $requests = [
        new ToolApprovalRequest('apr_paris', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_rome', 'weather', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ];

    $history = [
        new UserMessage('Weather in Paris and Rome'),
        new AssistantMessage('', [$paris, $rome], [], $requests),
        repeatedIdApprovalDecisions($requests, [true, true]),
    ];

    repeatedIdApprovalSent(fn (): mixed => Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages($history)->asText());

    repeatedIdApprovalSent(fn (): mixed => Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([...$history, new UserMessage('And again?')])->asText());

    expect($ran)->toBe([]);
});

it('still decides each call by its own approval when the ids are distinct', function (array $decisions): void {
    Http::fakeSequence()->push(repeatedIdApprovalResponsesTwoCalls('call_paris', 'call_rome'))->whenEmpty(Http::response(repeatedIdApprovalResponsesText('Done.')));
    $ran = [];

    $response = Prism::text()->using('openai', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withPrompt('Weather in Paris and Rome')->asText();

    $step = $response->steps->last();

    expect($ran)->toBe([])
        ->and($step->toolApprovalRequests)->toHaveCount(2)
        ->and(array_map(fn (ToolApprovalRequest $request): string => $request->toolCallId, $step->toolApprovalRequests))->toBe(['call_paris', 'call_rome']);

    Prism::text()->using('openai', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
        ->withMessages([...$response->messages, repeatedIdApprovalDecisions($step->toolApprovalRequests, $decisions)])
        ->asText();

    $expected = array_values(array_filter(['Paris', 'Rome'], fn (string $city, int $i): bool => $decisions[$i], ARRAY_FILTER_USE_BOTH));

    expect($ran)->toBe($expected);
})->with('repeatedIdApproval mixed decisions');

/**
 * A stored Responses step of two gated calls, each with its approval
 * request, then the decisions; resumed, and what was sent read back.
 *
 * @param  array{0: string, 1: string}  $itemIds
 * @param  list<bool>  $decisions
 * @param  list<string>  $ran
 * @return array{0: ?string, 1: list<array<string, mixed>>}
 */
function repeatedIdApprovalStoredResponsesStep(array $itemIds, string $callId, array $decisions, array &$ran): array
{
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalResponsesText('Done.')));
    $calls = [
        new ToolCall($itemIds[0], 'weather', ['city' => 'Paris'], $callId),
        new ToolCall($itemIds[1], 'weather', ['city' => 'Rome'], $callId),
    ];
    $requests = [
        new ToolApprovalRequest('apr_paris', $itemIds[0], ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_rome', $itemIds[1], ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ];
    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
            ->withMessages([
                new UserMessage('Weather in Paris and Rome'),
                new AssistantMessage('', $calls, [], $requests),
                repeatedIdApprovalDecisions($requests, $decisions),
            ])->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    $sent = Http::recorded()->isEmpty() ? [] : json_decode((string) Http::recorded()->last()[0]->body(), true)['input'];

    return [$code, array_values(array_filter($sent, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'))];
}

it('runs no gated call of a stored OpenAI Responses step whose two calls share one id and call_id', function (array $decisions): void {
    $ran = [];
    [$code, $outputs] = repeatedIdApprovalStoredResponsesStep(['call_same', 'call_same'], 'call_same', $decisions, $ran);

    // Both approval requests name one call id, so neither decides a call:
    // both are denied, and the step goes back with each id sent once.
    expect($ran)->toBe([])
        ->and($code)->toBeNull()
        ->and(Http::recorded())->toHaveCount(1)
        ->and(array_column($outputs, 'output'))->toBe([G392_REASON, G392_REASON])
        ->and(array_unique(array_column($outputs, 'call_id')))->toHaveCount(2);
})->with('repeatedIdApproval mixed decisions');

/*
 * The repeated-id guard keys on the id the model gave the call: on Responses
 * that is the call_id, not the item id. Two calls under one call_id with
 * distinct item ids repeat an id as much as two calls with one item id.
 */
it('runs no gated call of a stored OpenAI Responses step whose two calls share one call_id under distinct item ids', function (array $decisions): void {
    $ran = [];
    [$code, $outputs] = repeatedIdApprovalStoredResponsesStep(['fc_first', 'fc_second'], 'call_same', $decisions, $ran);

    expect($ran)->toBe([])
        ->and($code)->toBeNull()
        ->and(Http::recorded())->toHaveCount(1)
        ->and(array_column($outputs, 'output'))->toBe([G392_REASON, G392_REASON])
        ->and(array_unique(array_column($outputs, 'call_id')))->toHaveCount(2);
})->with('repeatedIdApproval mixed decisions');

/*
 * One model response whose calls share an id is refused when it is received,
 * before any approval is asked for (RepeatedIdInOneResponseTest has every
 * provider and path).
 */
it('refuses an OpenAI Responses reply whose two calls share one call_id before asking for any approval', function (): void {
    Http::fakeSequence()->push(repeatedIdApprovalResponsesTwoCalls('call_same', 'call_same'))->whenEmpty(Http::response(repeatedIdApprovalResponsesText('Done.')));
    $ran = [];

    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withTools([repeatedIdApprovalTool($ran)])->withMaxSteps(3)
            ->withPrompt('Weather in Paris and Rome')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('duplicate_tool_call_id');

    expect($ran)->toBe([])
        ->and(Http::recorded())->toHaveCount(1);
});

/*
 * A result belongs to one call. A gated call that shares its id with an
 * ungated call that already ran could be taken as done by that call's result,
 * so such a step is refused before anything runs. Found by the
 * approval-pairing property tests (seeds 1206289, 2032074, 3055834).
 */

/**
 * @param  list<string>  $ran
 * @return list<\Prism\Prism\Tool>
 */
function repeatedIdApprovalSharedIdTools(array &$ran): array
{
    // A plain loop, not an arrow function: an arrow function captures $ran by
    // value, and the tools would record into a copy.
    $tools = [];

    foreach (['gate_x', 'gate_y', 'free_x'] as $name) {
        $tool = Tool::as($name)->for("Tool {$name}")->withStringParameter('token', 'Which call')
            ->using(function (string $token) use (&$ran): string {
                $ran[] = $token;

                return "ran:{$token}";
            });

        $tools[] = $name === 'free_x' ? $tool : $tool->requiresApproval();
    }

    return $tools;
}

/**
 * Every tool result recorded after the step, by token.
 *
 * @param  array<int, mixed>  $results
 * @return array<string, list<string>>
 */
function repeatedIdApprovalResultsByToken(array $results): array
{
    $out = [];

    foreach ($results as $result) {
        $out[(string) ($result->args['token'] ?? '?')][] = (string) $result->result;
    }

    ksort($out);

    return $out;
}

/**
 * @param  list<array{0: string, 1: string, 2: string}>  $calls  [id, tool, token]
 * @param  list<string>  $prior  tokens that already have a result
 * @return list<mixed>
 */
function repeatedIdApprovalSharedIdHistory(array $calls, array $prior): array
{
    $toolCalls = array_map(fn (array $c): ToolCall => new ToolCall($c[0], $c[1], ['token' => $c[2]]), $calls);
    $results = array_values(array_map(
        fn (array $c): ToolResult => new ToolResult($c[0], $c[1], ['token' => $c[2]], "prior:{$c[2]}"),
        array_filter($calls, fn (array $c): bool => in_array($c[2], $prior, true)),
    ));

    return [
        new UserMessage('Do the things'),
        new AssistantMessage('', $toolCalls, [], []),
        new ToolResultMessage($results, []),
        new ToolResultMessage([], []),
    ];
}

it('runs nothing of a step where a gated call shares its id with an ungated call that already ran (text)', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];

    repeatedIdApprovalSent(fn (): mixed => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages(repeatedIdApprovalSharedIdHistory([['a', 'gate_x', 't0'], ['a', 'free_x', 't1']], ['t1']))
        ->asText());

    expect($ran)->toBe([]);
});

it('runs nothing of a step where a gated call shares its id with an ungated call that already ran (structured)', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];

    repeatedIdApprovalSent(fn (): mixed => Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages(repeatedIdApprovalSharedIdHistory([['a', 'free_x', 't0'], ['a', 'gate_y', 't5']], ['t0']))
        ->asStructured());

    expect($ran)->toBe([]);
});

it('refuses a step whose calls have empty ids (stream)', function (): void {
    Http::fake(['*' => Http::response("data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"Done.\"}],\"role\":\"model\"},\"finishReason\":\"STOP\"}],\"usageMetadata\":{\"promptTokenCount\":1,\"candidatesTokenCount\":1,\"totalTokenCount\":2},\"modelVersion\":\"test-model\"}\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];

    repeatedIdApprovalRefused(fn (): Generator => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages(repeatedIdApprovalSharedIdHistory([['', 'free_x', 't1'], ['', 'gate_x', 't3']], ['t1']))
        ->asStream(), 'invalid_tool_call_id');

    expect($ran)->toBe([]);
});

/*
 * Decisions apply only to the step being resumed: the newest step with tool
 * calls. A gated call in an EARLIER step that has no result of its own is
 * denied, once, whatever was decided for it. And an approval id names one
 * request: a step whose requests repeat an approval id runs none of its
 * gated calls.
 */

const G392_LATER_STEP_REASON = 'Tool call was not run because a later step replaced it';

/**
 * @return array{0: AssistantMessage, 1: AssistantMessage}
 */
function repeatedIdApprovalOlderAndNewerSteps(): array
{
    return [
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 'old'])], [], [new ToolApprovalRequest('apr_old', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 'new'])], [], [new ToolApprovalRequest('apr_new', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
    ];
}

/**
 * @param  array<int, mixed>  $messages
 * @return array<string, list<string>>
 */
function repeatedIdApprovalAllResultsByToken(array $messages): array
{
    $results = [];

    foreach ($messages as $message) {
        if ($message instanceof ToolResultMessage) {
            $results = [...$results, ...$message->toolResults];
        }
    }

    return repeatedIdApprovalResultsByToken($results);
}

it('denies, once, a gated call of an earlier step that a later step replaced, whatever was decided for it', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    [$older, $newer] = repeatedIdApprovalOlderAndNewerSteps();

    $resumed = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([new UserMessage('Do the things'), $older, $newer, new ToolResultMessage([], [new ToolApprovalResponse('apr_old', true)])])
        ->asText();

    $sent = $resumed->steps->first()->messages;

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalAllResultsByToken($sent))->toBe(['new' => ['No approval response provided'], 'old' => [G392_LATER_STEP_REASON]])
        ->and($sent[2])->toBeInstanceOf(ToolResultMessage::class)
        ->and($sent[2]->toolResults[0]->args)->toBe(['token' => 'old']);

    // Resumed again, approving everything: nothing runs, and nothing is denied twice.
    $again = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([...$resumed->messages->all(), new ToolResultMessage([], [new ToolApprovalResponse('apr_old', true), new ToolApprovalResponse('apr_new', true)])])
        ->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalAllResultsByToken($again->steps->first()->messages))->toBe(['new' => ['No approval response provided'], 'old' => [G392_LATER_STEP_REASON]]);
});

it('reports the denial of a replaced earlier call on a streamed resume', function (): void {
    Http::fake(['*' => Http::response("data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"Done.\"}],\"role\":\"model\"},\"finishReason\":\"STOP\"}],\"usageMetadata\":{\"promptTokenCount\":1,\"candidatesTokenCount\":1,\"totalTokenCount\":2},\"modelVersion\":\"test-model\"}\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];
    [$older, $newer] = repeatedIdApprovalOlderAndNewerSteps();

    $events = iterator_to_array(Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([new UserMessage('Do the things'), $older, new ToolResultMessage([], [new ToolApprovalResponse('apr_old', true)]), $newer, new ToolResultMessage([], [new ToolApprovalResponse('apr_new', true)])])
        ->asStream(), false);

    $results = array_values(array_filter($events, fn (StreamEvent $event): bool => $event instanceof ToolResultEvent));

    expect($ran)->toBe(['new'])
        ->and(array_map(fn (ToolResultEvent $event): array => [$event->toolResult->args['token'], $event->success], $results))
        ->toBe([['old', false], ['new', true]])
        ->and($results[0]->toolResult->result)->toBe(G392_LATER_STEP_REASON);
});

it('runs no gated call of a step whose requests repeat an approval id (text)', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    $step = new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 't0']), new ToolCall('b', 'gate_x', ['token' => 't1'])], [], [
        new ToolApprovalRequest('apr_same', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_same', 'b', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ]);

    $resumed = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([new UserMessage('Do the things'), $step, new ToolResultMessage([], [new ToolApprovalResponse('apr_same', true)])])
        ->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalAllResultsByToken($resumed->steps->first()->messages))->toBe(['t0' => [G392_REASON], 't1' => [G392_REASON]]);
});

it('runs no gated call of a step whose requests repeat an approval id (structured)', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];
    $step = new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 't0']), new ToolCall('b', 'gate_y', ['token' => 't1'])], [], [
        new ToolApprovalRequest('apr_same', 'b', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_same', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ]);

    Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([new UserMessage('Do the things'), $step, new ToolResultMessage([], [new ToolApprovalResponse('apr_same', true)])])
        ->asStructured();

    expect($ran)->toBe([]);
});

/*
 * A result answers only a call of the step it directly follows. A result
 * recorded after a later step answers a call of neither (on the wire it would
 * pair with the later step's call, or with none), so the request is refused
 * before anything runs.
 */

/**
 * @return list<mixed>
 */
function repeatedIdApprovalResultAfterLaterStep(string $laterId): array
{
    return [
        new UserMessage('Do the things'),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 't0'])], [], [new ToolApprovalRequest('apr_t0', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new AssistantMessage('', [new ToolCall($laterId, 'gate_x', ['token' => 'l0'])]),
        new ToolResultMessage([new ToolResult('a', 'gate_x', ['token' => 't0'], 'recorded:t0')], []),
    ];
}

/**
 * The segments expected after one resume of repeatedIdApprovalResultAfterLaterStep().
 *
 * @return array<int, list<string>>
 */
function repeatedIdApprovalResultAfterLaterStepSegments(string $laterId): array
{
    $later = ['a|gate_x|{"token":"t0"}|recorded:t0'];

    if ($laterId !== 'a') {
        $later[] = $laterId.'|gate_x|{"token":"l0"}|No approval response provided';
    }

    return [1 => ['a|gate_x|{"token":"t0"}|'.G392_LATER_STEP_REASON], 3 => $later];
}

dataset('repeatedIdApproval later step ids', [
    'the later call has another id' => ['b'],
    'the later call reuses the id' => ['a'],
]);

it('runs nothing for a result recorded after a later step it does not answer (text)', function (string $laterId): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];

    if ($laterId !== 'a') {
        repeatedIdApprovalSent(fn (): mixed => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
            ->withMessages(repeatedIdApprovalResultAfterLaterStep($laterId))
            ->asText());

        expect($ran)->toBe([]);

        return;
    }

    // The later call reuses the id: the result answers it, and the earlier
    // call is denied as replaced.
    $resumed = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages(repeatedIdApprovalResultAfterLaterStep($laterId))
        ->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalResultsBySegment($resumed->steps->first()->messages))->toBe(repeatedIdApprovalResultAfterLaterStepSegments($laterId));

    // Resumed again, approving everything: nothing runs and nothing is added.
    $again = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([...$resumed->messages->all(), new ToolResultMessage([], [new ToolApprovalResponse('apr_t0', true)])])
        ->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalResultsBySegment($again->steps->first()->messages))->toBe(repeatedIdApprovalResultAfterLaterStepSegments($laterId));
})->with('repeatedIdApproval later step ids');

it('runs nothing for a result recorded after a later step it does not answer (stream)', function (string $laterId): void {
    Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];

    if ($laterId !== 'a') {
        repeatedIdApprovalSent(fn (): Generator => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
            ->withMessages(repeatedIdApprovalResultAfterLaterStep($laterId))
            ->asStream());

        expect($ran)->toBe([]);

        return;
    }

    $events = iterator_to_array(Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages(repeatedIdApprovalResultAfterLaterStep($laterId))
        ->asStream(), false);

    $results = array_values(array_filter($events, fn (StreamEvent $event): bool => $event instanceof ToolResultEvent));

    expect($ran)->toBe([])
        ->and(array_map(fn (ToolResultEvent $event): array => [$event->toolResult->args['token'], $event->toolResult->result, $event->success], $results))
        ->toBe([['t0', G392_LATER_STEP_REASON, false]]);
})->with('repeatedIdApproval later step ids');

/*
 * A call is done when its own step's segment holds its result, even when the
 * stored arguments of that result differ from the call's (stored lossily or
 * redacted), and whatever an earlier step holds.
 */

/**
 * @param  list<string>  $ran
 */
function repeatedIdApprovalTransferTool(array &$ran): \Prism\Prism\Tool
{
    return Tool::as('transfer')->for('Transfer')->withStringParameter('to', 'To')->withStringParameter('memo', 'Memo', false)
        ->using(function (string $to, ?string $memo = null) use (&$ran): string {
            $ran[] = $to.':'.($memo ?? '-');

            return 'sent';
        })->requiresApproval();
}

dataset('repeatedIdApproval earlier same-id call', [
    'the earlier call has its own result' => [true],
    'the earlier call has no result' => [false],
]);

it('does not run again a call whose recorded result differs from its arguments', function (bool $earlierHasResult): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    $history = [
        new UserMessage('Pay'),
        new AssistantMessage('', [new ToolCall('transfer', 'transfer', ['to' => 'B'])]),
    ];

    if ($earlierHasResult) {
        $history[] = new ToolResultMessage([new ToolResult('transfer', 'transfer', ['to' => 'B'], 'sent:B')], []);
    }

    $history[] = new AssistantMessage('', [new ToolCall('transfer', 'transfer', ['to' => 'B', 'memo' => 'x'])], [], [new ToolApprovalRequest('apr_n', 'transfer', ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $history[] = new ToolResultMessage([new ToolResult('transfer', 'transfer', ['to' => 'B'], 'sent:B:x')], [new ToolApprovalResponse('apr_n', true)]);

    $resumed = Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTransferTool($ran)])->withMaxSteps(3)
        ->withMessages($history)
        ->asText();

    $segments = array_values(repeatedIdApprovalResultsBySegment($resumed->steps->first()->messages));

    expect($ran)->toBe([])
        ->and($segments)->toBe([
            [$earlierHasResult ? 'transfer|transfer|{"to":"B"}|sent:B' : 'transfer|transfer|{"to":"B"}|'.G392_LATER_STEP_REASON],
            ['transfer|transfer|{"to":"B"}|sent:B:x'],
        ]);
})->with('repeatedIdApproval earlier same-id call');

it('runs a later call identical to an earlier one once on its own approval, and not again', function (): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('Done.')));
    $ran = [];
    $history = [
        new UserMessage('Pay'),
        new AssistantMessage('', [new ToolCall('transfer', 'transfer', ['to' => 'B'])]),
        new ToolResultMessage([new ToolResult('transfer', 'transfer', ['to' => 'B'], 'sent:B')], []),
        new AssistantMessage('', [new ToolCall('transfer', 'transfer', ['to' => 'B'])], [], [new ToolApprovalRequest('apr_l', 'transfer', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_l', true)]),
    ];

    $first = Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTransferTool($ran)])->withMaxSteps(3)
        ->withMessages($history)
        ->asText();

    expect($ran)->toBe(['B:-']);

    Prism::text()->using('gemini', 'test-model')->withTools([repeatedIdApprovalTransferTool($ran)])->withMaxSteps(3)
        ->withMessages([...$first->messages->all(), new ToolResultMessage([], [new ToolApprovalResponse('apr_l', true)])])
        ->asText();

    expect($ran)->toBe(['B:-']);
});

/*
 * A result recorded without arguments (a refused stored call is recorded that
 * way) is attributed by the segment it is recorded in. It answers the call of
 * that step, never a call of another step with the same id, name and empty
 * arguments.
 */

/**
 * The results in each step's segment, by the step's position in $messages.
 *
 * @param  array<int, mixed>  $messages
 * @return array<int, list<string>>
 */
function repeatedIdApprovalResultsBySegment(array $messages): array
{
    $messages = array_values($messages);
    $out = [];
    $step = null;

    foreach ($messages as $i => $message) {
        if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
            $step = $i;
            $out[$step] = [];
        } elseif ($message instanceof ToolResultMessage && $step !== null) {
            foreach ($message->toolResults as $result) {
                $out[$step][] = $result->toolCallId.'|'.$result->toolName.'|'.json_encode($result->args).'|'.$result->result;
            }
        }
    }

    return $out;
}

it('keeps a result recorded without arguments with the step it follows', function (string $path): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];
    $history = [
        new UserMessage('Do the things'),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', [])]),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['raw' => 'r'])], [], [new ToolApprovalRequest('apr_r', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([new ToolResult('a', 'gate_x', [], 'refused:r')], [new ToolApprovalResponse('apr_r', true)]),
    ];

    $resumed = $path === 'structured'
        ? Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStructured()
        : Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asText();

    expect($ran)->toBe([])
        ->and(repeatedIdApprovalResultsBySegment($resumed->steps->first()->messages))->toBe([
            1 => ['a|gate_x|[]|'.G392_LATER_STEP_REASON],
            3 => ['a|gate_x|[]|refused:r'],
        ]);
})->with(['text', 'structured']);

it('runs nothing of a step whose two calls share an id, whatever results are recorded for them', function (string $path): void {
    Http::fakeSequence()->whenEmpty(Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];
    $history = [
        new UserMessage('Do the things'),
        new AssistantMessage('', [new ToolCall('a', 'gate_x', ['token' => 't0']), new ToolCall('a', 'gate_x', ['token' => 't1'])], [], [
            new ToolApprovalRequest('apr_t0', 'a', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        ]),
        new ToolResultMessage([new ToolResult('a', 'gate_x', ['token' => 't0'], 'recorded:t0')], []),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_t0', true)]),
        new ToolResultMessage([new ToolResult('a', 'gate_x', ['token' => 't1'], 'recorded:t1')], []),
    ];

    repeatedIdApprovalSent(fn (): mixed => $path === 'structured'
        ? Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStructured()
        : Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asText());

    expect($ran)->toBe([]);
})->with(['text', 'structured']);

/*
 * An approval id names one request across the whole conversation. A step
 * whose request carries an approval id that a request of another step also
 * carries does not run the call that request names, whatever was decided; the
 * call gets the repeated-id denial, once.
 */

/**
 * @param  list<string>  $ran
 * @return array{history: list<mixed>, events: int}
 */
function repeatedIdApprovalApprovalOnceRun(string $path, string $id, string $form, string $position, bool $resend, array &$ran): array
{
    $parked = new AssistantMessage('', [new ToolCall('x', 'gate_x', ['token' => 't0'])], [], [new ToolApprovalRequest('apr_x', 'x', ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $first = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)
        ->withMessages([new UserMessage('Do the things'), $parked, new ToolResultMessage([], [new ToolApprovalResponse('apr_x', true)])])
        ->asText();
    $history = $first->messages->all();
    $copy = new AssistantMessage('', [new ToolCall($id, 'gate_x', $form === 'string' ? '{"token":"n1"}' : ['token' => 'n1'])], [], [new ToolApprovalRequest('apr_x', $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $resultAt = array_key_last(array_filter($history, fn (Message $m): bool => $m instanceof ToolResultMessage && $m->toolResults !== []));

    $history = $position === 'after'
        ? [...$history, $copy]
        : [...array_slice($history, 0, $resultAt), $copy, ...array_slice($history, $resultAt)];

    if ($resend) {
        $history[] = new ToolResultMessage([], [new ToolApprovalResponse('apr_x', true)]);
    }

    $events = 0;

    for ($round = 0; $round < 3; $round++) {
        if ($path === 'stream') {
            $results = [];

            foreach (Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStream() as $event) {
                if ($event instanceof ToolResultEvent && ($event->toolResult->args['token'] ?? null) === 'n1') {
                    $results[] = $event->toolResult;
                    $events++;
                }
            }

            $history = [...$history, ...($results !== [] ? [new ToolResultMessage($results, [])] : []), new AssistantMessage('Done.')];
        } elseif ($path === 'structured') {
            $response = Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStructured();
            $history = [...$response->steps->first()->messages, new AssistantMessage($response->text)];
        } else {
            $history = Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asText()->messages->all();
        }

        $history[] = new UserMessage('And again?');
    }

    return ['history' => $history, 'events' => $events];
}

dataset('repeatedIdApproval approval id reused by a later step', [
    'same id, after the result, decision sent again' => ['x', 'array', 'after', true],
    'same id, text arguments, after the result, decision sent again' => ['x', 'string', 'after', true],
    'other id, after the result, decision sent again' => ['y', 'array', 'after', true],
    'other id, before the result' => ['y', 'array', 'before', false],
    'other id, before the result, decision sent again' => ['y', 'array', 'before', true],
    'other id, text arguments, after the result, decision sent again' => ['y', 'string', 'after', true],
    'other id, text arguments, before the result' => ['y', 'string', 'before', false],
    'other id, text arguments, before the result, decision sent again' => ['y', 'string', 'before', true],
]);

it('runs no call whose request reuses an approval id of another step', function (string $path, string $id, string $form, string $position, bool $resend): void {
    Http::fake(fn (Request $request) => str_contains($request->url(), 'streamGenerateContent')
        ? Http::response('data: '.json_encode(repeatedIdApprovalGeminiText('{"answer":"done"}'))."\n\n", 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];

    if ($position === 'before') {
        // The copy recorded before the earlier step's result leaves that
        // result after a step it does not answer. A result naming no call of
        // its step is sent under its own id (the shared wire-id rule), so the
        // conversation goes on; n1 never runs, decided or not.
        $code = null;

        try {
            repeatedIdApprovalApprovalOnceRun($path, $id, $form, $position, $resend, $ran);
        } catch (PrismException $e) {
            $code = $e->code();
        }

        expect($code)->toBeNull()
            ->and($ran)->toBe(['t0'])
            ->and(Http::recorded())->toHaveCount(4);

        return;
    }

    $out = repeatedIdApprovalApprovalOnceRun($path, $id, $form, $position, $resend, $ran);

    $outcomes = [];

    foreach ($out['history'] as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                if (($result->args['token'] ?? null) === 'n1') {
                    $outcomes[] = (string) $result->result;
                }
            }
        }
    }

    expect($ran)->toBe(['t0'])
        ->and($outcomes)->toBe([G392_REASON]);

    if ($path === 'stream') {
        expect($out['events'])->toBe(1);
    }
})->with(['text', 'structured', 'stream'])->with('repeatedIdApproval approval id reused by a later step');

dataset('repeatedIdApproval copy recorded before the decision', [
    'the copy holds the new call' => [false],
    'the copy holds the old and the new call' => [true],
]);

it('runs no call of a copy recorded before the decision that reuses its approval id', function (string $path, bool $withOld): void {
    Http::fake(fn (Request $request) => str_contains($request->url(), 'streamGenerateContent')
        ? Http::response('data: '.json_encode(repeatedIdApprovalGeminiText('{"answer":"done"}'))."\n\n", 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(repeatedIdApprovalGeminiText('{"answer":"done"}')));
    $ran = [];
    $old = new ToolCall('x', 'gate_x', ['token' => 't0']);
    $new = new ToolCall('x', 'gate_x', ['token' => 'n1']);
    $history = [
        new UserMessage('Do the things'),
        new AssistantMessage('', [$old], [], [new ToolApprovalRequest('apr_x', 'x', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new AssistantMessage('', $withOld ? [$old, $new] : [$new], [], [new ToolApprovalRequest('apr_x', 'x', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_x', true)]),
    ];

    if ($withOld) {
        // The copy holds two calls with one id: refused, nothing runs.
        repeatedIdApprovalSent(fn (): mixed => match ($path) {
            'stream' => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStream(),
            'structured' => Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStructured(),
            default => Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asText(),
        });

        expect($ran)->toBe([]);

        return;
    }

    $results = [];

    if ($path === 'stream') {
        foreach (Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStream() as $event) {
            if ($event instanceof ToolResultEvent) {
                $results[] = $event->toolResult->args['token'].'|'.$event->toolResult->result;
            }
        }
    } else {
        $response = $path === 'structured'
            ? Prism::structured()->using('gemini', 'test-model')->withSchema(repeatedIdApprovalSchema())->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asStructured()
            : Prism::text()->using('gemini', 'test-model')->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages($history)->asText();

        foreach ($response->steps->first()->messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $results[] = $result->args['token'].'|'.$result->result;
                }
            }
        }
    }

    sort($results);
    $expected = ['n1|'.G392_REASON, 't0|'.G392_LATER_STEP_REASON];
    sort($expected);

    expect($ran)->toBe([])
        ->and($results)->toBe($expected);
})->with(['text', 'structured', 'stream'])->with('repeatedIdApproval copy recorded before the decision');

/*
 * A provider step whose calls share an id is refused when it is received:
 * no tool runs, gated or not, and no second request is sent.
 */
it('runs no call of a provider step whose calls share an id, gated or not, and sends nothing more', function (bool $gated): void {
    Http::fakeSequence()->push(repeatedIdApprovalResponsesTwoCalls('call_same', 'call_same'))->whenEmpty(Http::response(repeatedIdApprovalResponsesText('Done.')));
    $ran = [];
    $tool = Tool::as('weather')->for('Weather for a city')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        });

    if ($gated) {
        $tool->requiresApproval();
    }

    $code = null;

    try {
        Prism::text()->using('openai', 'test-model')->withTools([$tool])->withMaxSteps(3)
            ->withPrompt('Weather in Paris and Rome')->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('duplicate_tool_call_id');

    expect($ran)->toBe([])
        ->and(Http::recorded())->toHaveCount(1);
})->with(['ungated' => false, 'gated' => true]);

/*
 * An id repeated in an earlier step is renamed on the wire (the shared
 * wire-id rule), so a resume over it is sendable: the approved call runs on
 * its own approval, and the request carries each id once.
 */

/**
 * @return list<mixed>
 */
function repeatedIdApprovalResumeRepeatingAnEarlierId(string $provider): array
{
    $first = $provider === 'openai'
        ? new ToolCall('fc_1', 'free_x', ['token' => 't0'], 'call_1')
        : new ToolCall('toolu_1', 'free_x', ['token' => 't0']);
    $gated = $provider === 'openai'
        ? new ToolCall('fc_2', 'gate_x', ['token' => 'n1'], 'call_1')
        : new ToolCall('toolu_1', 'gate_x', ['token' => 'n1']);

    return [
        new UserMessage('Do the things'),
        new AssistantMessage('', [$first]),
        new ToolResultMessage([new ToolResult($first->id, 'free_x', ['token' => 't0'], 'ran:t0', $first->resultId)]),
        new UserMessage('And the gated one'),
        new AssistantMessage('', [$gated], [], [new ToolApprovalRequest('apr_n1', $gated->id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_n1', true)]),
    ];
}

it('runs the approved call of a resume whose id an earlier step used, once, and sends each id once', function (string $provider, string $path): void {
    Http::fake(['*' => Http::response(repeatedIdApprovalResponsesText('Done.'))]);
    $ran = [];

    $send = function () use ($provider, $path, &$ran): ?string {
        $pending = $path === 'structured'
            ? Prism::structured()->using($provider, 'test-model')->withSchema(repeatedIdApprovalSchema())
            : Prism::text()->using($provider, 'test-model');
        $pending->withTools(repeatedIdApprovalSharedIdTools($ran))->withMaxSteps(3)->withMessages(repeatedIdApprovalResumeRepeatingAnEarlierId($provider));

        try {
            match ($path) {
                'stream' => iterator_to_array($pending->asStream(), false),
                'structured' => $pending->asStructured(),
                default => $pending->asText(),
            };
        } catch (PrismException $e) {
            return $e->code();
        }

        return null;
    };

    expect($send())->toBeNull()
        ->and($ran)->toBe(['n1'])
        ->and(Http::recorded())->toHaveCount(1);

    $body = $path === 'stream' ? null : json_decode((string) Http::recorded()->first()[0]->body(), true);

    if ($body !== null) {
        $ids = $provider === 'openai'
            ? array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'), 'call_id')
            : array_merge(...array_map(fn (array $message): array => array_column(array_filter(is_array($message['content']) ? $message['content'] : [], fn (array $block): bool => ($block['type'] ?? null) === 'tool_use'), 'id'), $body['messages']));

        expect($ids)->toHaveCount(2)
            ->and(array_unique($ids))->toHaveCount(2);
    }
})->with(['openai', 'anthropic'])->with(['text', 'structured', 'stream']);
