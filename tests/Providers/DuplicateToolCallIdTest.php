<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Support\ToolCallWireIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use stdClass;
use Throwable;

require_once __DIR__.'/../Fixtures/WireIdConversations.php';

/*
|--------------------------------------------------------------------------
| Every tool call goes out with its own id, and every result with its call's
|--------------------------------------------------------------------------
|
| A conversation can hold one tool-call id more than once: a provider that
| numbers calls per response ("0", "1", ...), a call a host records again, a
| model repeating an id inside one response. Each call is sent under an id of
| its own (the corpus wire-id form), and each result under the id of the call
| it answers, paired in order. Only a request whose pairing is ambiguous is
| refused before anything is sent. Judged on what goes out.
|
*/

const DUPLICATE_ID_TEXT = 'Two tool calls or two tool results in this request would be sent with the same id, so they could not be told apart.';

/** Every map that sends tool-call ids, by label. */
function duplicateIdProviders(): array
{
    return ['anthropic', 'openai', 'openai-chat', 'mistral', 'azure', 'deepseek', 'groq', 'openrouter', 'openrouter-cached', 'qwen', 'requesty', 'requesty-cached', 'xai', 'z'];
}

function configureDuplicateIdProvider(string $label): string
{
    config()->set('prism.providers.openai.api_format', $label === 'openai-chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://azure.test/openai');

    foreach (['openai', 'anthropic', 'groq', 'mistral', 'openrouter', 'requesty', 'deepseek', 'qwen', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.$name.api_key", 'fake');
    }

    return match ($label) {
        'openai-chat' => 'openai',
        'openrouter-cached' => 'openrouter',
        'requesty-cached' => 'requesty',
        default => $label,
    };
}

/** A call asking for $q, with the Responses call_id the OpenAI Responses map sends. */
function dupCall(string $id, string $q): ToolCall
{
    return new ToolCall($id, 'probe', ['q' => $q], 'call_'.$id);
}

/** The result of the call that asked for $q. */
function dupResult(string $id, string $q): ToolResult
{
    return new ToolResult($id, 'probe', ['q' => $q], 'ok '.$q, 'call_'.$id);
}

/**
 * @param  list<ToolResult>  $results
 */
function dupResults(string $label, array $results): ToolResultMessage
{
    $message = new ToolResultMessage($results);

    return str_ends_with($label, '-cached') ? $message->withProviderOptions(['cacheType' => 'ephemeral']) : $message;
}

/**
 * @param  list<mixed>  $messages
 */
function sendDuplicateIdRequest(string $label, string $mode, array $messages): ?Throwable
{
    // Whatever is sent is answered with an error: the test reads only what went out.
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);
    $provider = configureDuplicateIdProvider($label);
    $pending = Prism::text()->using($provider, 'm')->withMessages($messages);

    try {
        if ($mode === 'stream') {
            foreach ($pending->asStream() as $event) {
                // drain
            }
        } else {
            $pending->asText();
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/**
 * Every result on the wire, in order, with the id it names and its text:
 * Chat Completions `tool_call_id` (on a message or a content entry),
 * Anthropic `tool_use_id`, Responses `function_call_output` `call_id`.
 *
 * @return list<array{0: string, 1: string}>
 */
function wireResults(mixed $node): array
{
    if (! is_array($node)) {
        return [];
    }

    $found = [];
    $text = fn (mixed $value): string => is_string($value) ? $value : (string) json_encode($value);

    if (isset($node['tool_call_id']) && is_string($node['tool_call_id'])) {
        $found[] = [$node['tool_call_id'], $text($node['content'] ?? null)];
    } elseif (($node['type'] ?? null) === 'tool_result' && isset($node['tool_use_id'])) {
        $found[] = [$node['tool_use_id'], $text($node['content'] ?? null)];
    } elseif (($node['type'] ?? null) === 'function_call_output') {
        $found[] = [$node['call_id'], $text($node['output'] ?? null)];
    }

    foreach ($node as $child) {
        $found = [...$found, ...wireResults($child)];
    }

    return $found;
}

/**
 * Every call on the wire, in order, with the id a result names it by, its
 * `q` argument, and (on Responses) its item id.
 *
 * @return list<array{0: string, 1: string, 2: string|null}>
 */
function wireCalls(mixed $node): array
{
    if (! is_array($node)) {
        return [];
    }

    $found = [];

    if (($node['type'] ?? null) === 'tool_use' && isset($node['id'])) {
        $found[] = [$node['id'], (string) data_get($node['input'], 'q'), null];
    } elseif (($node['type'] ?? null) === 'function_call') {
        $found[] = [$node['call_id'], (string) json_decode((string) $node['arguments'], true)['q'], $node['id'] ?? null];
    } elseif (($node['type'] ?? null) === 'function' && isset($node['id'], $node['function'])) {
        $found[] = [$node['id'], (string) json_decode((string) $node['function']['arguments'], true)['q'], null];
    }

    foreach ($node as $child) {
        $found = [...$found, ...wireCalls($child)];
    }

    return $found;
}

/**
 * The body of request $index.
 *
 * @return array<string, mixed>
 */
function dupSentBody(int $index): array
{
    return Http::recorded()->values()[$index][0]->data();
}

/**
 * Every call has its own wire id, every result names one call, and each
 * result carries the output of the call it names.
 *
 * @param  array<string, mixed>  $body
 */
function expectPairedOnTheWire(array $body): void
{
    $calls = wireCalls($body);
    $results = wireResults($body);
    $ids = array_column($calls, 0);

    expect($ids)->toBe(array_values(array_unique($ids)))
        ->and(array_column($results, 0))->toBe(array_values(array_unique(array_column($results, 0))));

    foreach ($results as [$id, $text]) {
        $at = array_search($id, $ids, true);
        expect($at)->not->toBeFalse("result {$id} names no call");
        expect($text)->toContain('ok '.$calls[$at][1]);
    }
}

/** The wire id a reuse of $id gets on $label, for n. */
function reusedWireId(string $label, string $id, int $n): string
{
    return $label === 'mistral' ? ToolCallWireIds::mistralWireId($id, $n) : ToolCallWireIds::wireId($id, $n);
}

/** The id a result names the call $id by on $label. */
function namedAs(string $label, string $id): string
{
    return $label === 'openai' ? 'call_'.$id : $id;
}

/**
 * The pinned vectors (prism-parity tools/harness-wire-ids, copied byte for
 * byte), each as a list of rows.
 *
 * @return array<string, array<string, mixed>>
 */
function wireIdVectors(): array
{
    $file = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true);

    return collect($file['vectors'])->keyBy('id')->all();
}

/**
 * Sends a corpus vector's messages through the map for $shape and checks the
 * call and result ids sent, or the refusal, against the vector.
 *
 * @param  array<string, mixed>  $vector
 */
function dupExpectSentThroughMap(string $shape, array $vector): void
{
    config()->set('prism.providers.openai.api_format', $shape === 'chat' ? 'chat_completions' : 'responses');
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

    $messages = [new UserMessage('go')];

    foreach ($vector['messages'] as $row) {
        $messages[] = $row['role'] === 'assistant'
            ? new AssistantMessage('', array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments'] ?? [], $call['call_id'] ?? null), $row['tool_calls']))
            : new ToolResultMessage(array_map(fn (array $result): ToolResult => new ToolResult($result['id'], $result['name'] ?? '', $result['arguments'] ?? [], $result['content'], $result['call_id'] ?? null), $row['results']));
    }

    $error = null;

    try {
        Prism::text()->using($shape === 'anthropic' ? 'anthropic' : 'openai', 'm')->withMessages($messages)->asText();
    } catch (PrismException $e) {
        $error = $e;
    }

    if (isset($vector['expected']['refused'])) {
        expect(Http::recorded())->toHaveCount(0)
            ->and($error?->errorCode())->toBe($vector['expected']['refused']);

        return;
    }

    $body = json_decode((string) Http::recorded()->values()[0][0]->body(), true);
    $calls = [];
    $results = [];

    foreach ($body[$shape === 'responses' ? 'input' : 'messages'] as $row) {
        foreach ($row['tool_calls'] ?? [] as $call) {
            $calls[] = $call['id'];
        }

        if (($row['role'] ?? null) === 'tool') {
            $results[] = [$row['tool_call_id'], $row['content']];
        }

        foreach ($shape === 'anthropic' && is_array($row['content'] ?? null) ? $row['content'] : [] as $block) {
            match ($block['type'] ?? null) {
                'tool_use' => $calls[] = $block['id'],
                'tool_result' => $results[] = [$block['tool_use_id'], $block['content']],
                default => null,
            };
        }

        match ($row['type'] ?? null) {
            'function_call' => $calls[] = $row['call_id'],
            'function_call_output' => $results[] = [$row['call_id'], $row['output']],
            default => null,
        };
    }

    $expectedCalls = [];
    $expectedResults = [];

    foreach ($vector['expected']['sent'] as $row) {
        foreach ($row['tool_calls'] ?? [] as $call) {
            $expectedCalls[] = $call['call_id'] ?? $call['id'];
        }

        foreach ($row['results'] ?? [] as $result) {
            $expectedResults[] = [$result['call_id'] ?? $result['id'], $result['content']];
        }
    }

    expect($calls)->toBe($expectedCalls)
        ->and($results)->toBe($expectedResults);
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

describe('the pinned corpus vectors', function (): void {
    it('pins the vectors file', function (): void {
        expect(hash_file('sha256', __DIR__.'/../Fixtures/wire-id-vectors.json'))
            ->toBe('8a2525c69c880a86c251703efaad92c93ba46935f7a41ebdef78db8b381a47f4');
    });

    it('sends every vector as pinned', function (string $shape, string $name): void {
        $vector = wireIdVectors()[$name];
        $rows = $vector['messages'];
        $responses = $shape === 'responses';
        $hasCallIds = collect($rows)->flatMap(fn (array $row): array => $row['tool_calls'] ?? [])->contains(fn (array $call): bool => isset($call['call_id']));

        if ($hasCallIds && ! $responses) {
            // A Responses vector: item ids and call_ids exist only there.
            expect($hasCallIds)->toBeTrue();

            return;
        }
        // A vector whose results carry a name or arguments is about the
        // messages, not the body: it is sent through the provider's map.
        $named = collect($rows)->flatMap(fn (array $row): array => $row['results'] ?? [])
            ->contains(fn (array $result): bool => isset($result['name']) || isset($result['arguments']));

        if ($named) {
            dupExpectSentThroughMap($shape, $vector);

            return;
        }

        // The call_id a result names its call by: the call's own, else its id.
        $callIdOf = [];
        $body = [];

        foreach ($rows as $row) {
            if ($row['role'] === 'assistant') {
                foreach ($row['tool_calls'] as $call) {
                    $callIdOf[$call['id']] = $call['call_id'] ?? $call['id'];
                }

                $body[] = match ($shape) {
                    'chat' => ['role' => 'assistant', 'tool_calls' => array_map(fn (array $call): array => ['id' => $call['id']], $row['tool_calls'])],
                    // A replayed stored block stands in for its call, as the map sends it.
                    'anthropic' => ['role' => 'assistant', 'content' => array_map(fn (array $call): array => ['type' => 'tool_use', 'id' => $call['id']], $row['content_blocks'] ?? $row['tool_calls'])],
                    'responses' => null,
                };

                if ($responses) {
                    foreach ($row['tool_calls'] as $call) {
                        $body[] = array_filter(['type' => 'function_call', 'id' => isset($call['call_id']) ? $call['id'] : null, 'call_id' => $call['call_id'] ?? $call['id']], fn (mixed $v): bool => $v !== null);
                    }
                }

                continue;
            }

            foreach ($row['results'] as $result) {
                $body[] = match ($shape) {
                    'chat' => ['role' => 'tool', 'tool_call_id' => $result['id'], 'content' => $result['content']],
                    'anthropic' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $result['id'], 'content' => $result['content']]]],
                    'responses' => ['type' => 'function_call_output', 'call_id' => $callIdOf[$result['id']] ?? $result['id'], 'output' => $result['content']],
                };
            }
        }

        $body = array_values(array_filter($body, fn (mixed $row): bool => $row !== null));
        $remap = match ($shape) {
            'chat' => fn (array $body): array => ToolCallWireIds::chat($body),
            'anthropic' => fn (array $body): array => ToolCallWireIds::anthropic($body),
            'responses' => fn (array $body): array => ToolCallWireIds::responses($body),
        };

        if (isset($vector['expected']['refused'])) {
            expect(fn (): array => $remap($body))->toThrow(PrismException::class, DUPLICATE_ID_TEXT);

            return;
        }

        $sent = $remap($body);
        $calls = [];
        $results = [];

        foreach ($sent as $row) {
            match (true) {
                isset($row['tool_calls']) => array_push($calls, ...array_map(fn (array $call): array => [$call['id'], null], $row['tool_calls'])),
                ($row['role'] ?? null) === 'tool' => $results[] = [$row['tool_call_id'], $row['content']],
                ($row['role'] ?? null) === 'assistant' => array_push($calls, ...array_map(fn (array $block): array => [$block['id'], null], $row['content'])),
                ($row['role'] ?? null) === 'user' => $results[] = [$row['content'][0]['tool_use_id'], $row['content'][0]['content']],
                ($row['type'] ?? null) === 'function_call' => $calls[] = [$row['call_id'], $row['id'] ?? null],
                ($row['type'] ?? null) === 'function_call_output' => $results[] = [$row['call_id'], $row['output']],
            };
        }

        $expectedCalls = [];
        $expectedResults = [];

        foreach ($vector['expected']['sent'] as $row) {
            foreach ($row['tool_calls'] ?? [] as $call) {
                $expectedCalls[] = $responses
                    ? [$call['call_id'] ?? $call['id'], isset($call['call_id']) ? $call['id'] : null]
                    : [$call['id'], null];
            }

            foreach ($row['results'] ?? [] as $result) {
                $expectedResults[] = [$responses ? ($result['call_id'] ?? $result['id']) : $result['id'], $result['content']];
            }
        }

        expect($calls)->toBe($expectedCalls)
            ->and($results)->toBe($expectedResults)
            // Idempotent: a body already remapped passes through byte-identical.
            ->and(json_encode($remap($sent)))->toBe(json_encode($sent));
    })->with(['chat', 'anthropic', 'responses'])->with(array_keys(wireIdVectors()));

    it('sends the pinned raw Responses items as pinned', function (string $name): void {
        $vector = collect(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['responses']['vectors'])->keyBy('id')[$name];

        if (isset($vector['expected']['refused'])) {
            expect(fn (): array => ToolCallWireIds::responses($vector['items']))->toThrow(PrismException::class, DUPLICATE_ID_TEXT);

            return;
        }

        $sent = ToolCallWireIds::responses($vector['items']);

        expect(json_encode($sent))->toBe(json_encode($vector['expected']['items']))
            // Idempotent: a body already remapped passes through byte-identical.
            ->and(json_encode(ToolCallWireIds::responses($sent)))->toBe(json_encode($sent));
    })->with(array_column(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['responses']['vectors'], 'id'));

    it('builds the pinned Responses input from messages as pinned', function (string $name): void {
        $vector = collect(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['responses']['built']['vectors'])->keyBy('id')[$name];

        config()->set('prism.providers.openai.api_format', 'responses');
        Http::fake(['api.openai.com/*' => Http::response([
            'id' => 'resp_1', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-5',
            'output' => [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'ok']]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
        ])]);

        $messages = array_map(function (array $message): Message {
            expect(array_keys($message))->toBe(['role', 'content']);

            return $message['role'] === 'user' ? new UserMessage($message['content']) : new AssistantMessage($message['content']);
        }, $vector['messages']);

        Prism::text()->using('openai', 'gpt-5')->withMessages($messages)->asText();

        // Both sides read with objects kept as objects: an empty object and
        // an empty list are different bytes on the wire.
        $sent = json_decode((string) Http::recorded()->values()[0][0]->body(), false);
        $expected = collect(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), false)->responses->built->vectors)->firstWhere('id', $name)->expected;

        expect(json_encode($sent->input, JSON_UNESCAPED_SLASHES))->toBe(json_encode($expected->items, JSON_UNESCAPED_SLASHES));
    })->with(array_column(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['responses']['built']['vectors'], 'id'));

    it('sends every core vector as pinned, or refuses it with the pinned code', function (string $name): void {
        $vector = collect(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['core']['vectors'])->keyBy('id')[$name];
        $provider = $vector['provider'];

        config()->set('prism.providers.openai.api_format', $provider === 'openai-chat' ? 'chat_completions' : 'responses');
        Http::fake(['*' => Http::response(['error' => ['message' => 'stop']], 400)]);

        $messages = array_map(function (array $message): Message {
            if ($message['role'] === 'user') {
                return new UserMessage($message['content']);
            }

            if ($message['role'] === 'assistant') {
                $calls = array_map(fn (array $call): ToolCall => new ToolCall(
                    $call['id'], $call['name'], $call['arguments'], $call['call_id'] ?? null,
                    $call['reasoning_id'] ?? null, isset($call['reasoning_id']) ? [] : null,
                ), $message['tool_calls'] ?? []);

                return new AssistantMessage($message['content'] ?? '', $calls, array_filter([
                    'content_blocks' => $message['content_blocks'] ?? null,
                    'output_items' => $message['output_items'] ?? null,
                ], fn (mixed $value): bool => $value !== null));
            }

            return new ToolResultMessage(array_map(fn (array $result): ToolResult => new ToolResult(
                $result['id'], $result['name'] ?? '', $result['arguments'] ?? [], $result['content'], $result['call_id'] ?? null,
            ), $message['results']));
        }, $vector['messages']);

        $error = null;

        try {
            Prism::text()->using($provider === 'openai-chat' || $provider === 'openai-responses' ? 'openai' : $provider, 'm')->withMessages($messages)->asText();
        } catch (PrismException $e) {
            $error = $e;
        }

        if (isset($vector['expected']['refused'])) {
            expect(Http::recorded())->toHaveCount(0)
                ->and($error?->errorCode())->toBe($vector['expected']['refused']);

            return;
        }

        // Both sides read with objects kept as objects: an empty object and
        // an empty list are different bytes on the wire.
        $sent = json_decode((string) Http::recorded()->values()[0][0]->body(), false);
        $expected = collect(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), false)->core->vectors)->firstWhere('id', $name)->expected;

        expect(json_encode($provider === 'anthropic' ? $sent->messages : $sent->input, JSON_UNESCAPED_SLASHES))
            ->toBe(json_encode($provider === 'anthropic' ? $expected->messages : $expected->items, JSON_UNESCAPED_SLASHES));
    })->with(array_column(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['core']['vectors'], 'id'));

    it('gives Mistral the pinned nine-character candidates, bumping n past a used id', function (): void {
        $mistral = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true)['mistral'];

        foreach ($mistral['candidates'] as $candidate) {
            expect(ToolCallWireIds::mistralWireId($candidate['id'], $candidate['n']))->toBe($candidate['candidate']);
        }

        $body = array_map(fn (array $row): array => ['role' => 'assistant', 'tool_calls' => array_map(fn (array $call): array => ['id' => $call['id']], $row['tool_calls'])], $mistral['bump']['messages']);
        $sent = ToolCallWireIds::chat($body, ToolCallWireIds::mistralWireId(...));

        expect(array_column($sent[0]['tool_calls'], 'id'))->toBe(array_column($mistral['bump']['expected']['sent'][0]['tool_calls'], 'id'));
    });
});

$pairedConversations = [
    'two calls with one id in one step' => [
        fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 'a'), dupCall('c1', 'b')]),
            dupResults($label, [dupResult('c1', 'a'), dupResult('c1', 'b')]),
        ],
        fn (string $label): array => [namedAs($label, 'c1'), reusedWireId($label, namedAs($label, 'c1'), 1)],
    ],
    'a changed copy of a call in a later step' => [
        fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 'a')]),
            dupResults($label, [dupResult('c1', 'a')]),
            new AssistantMessage('', [dupCall('c1', 'b')]),
            dupResults($label, [dupResult('c1', 'b')]),
        ],
        fn (string $label): array => [namedAs($label, 'c1'), reusedWireId($label, namedAs($label, 'c1'), 1)],
    ],
    'ids numbered per response, "0" in every step, twice in one' => [
        fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('0', 'a')]),
            dupResults($label, [dupResult('0', 'a')]),
            new AssistantMessage('', [dupCall('0', 'b'), dupCall('0', 'c')]),
            dupResults($label, [dupResult('0', 'b'), dupResult('0', 'c')]),
        ],
        fn (string $label): array => [namedAs($label, '0'), reusedWireId($label, namedAs($label, '0'), 1), reusedWireId($label, namedAs($label, '0'), 2)],
    ],
    'ids that were already remapped' => [
        fn (string $label): array => [
            new UserMessage('go'),
            new AssistantMessage('', [dupCall('c1', 'a'), dupCall('c1_1', 'b')]),
            dupResults($label, [dupResult('c1', 'a'), dupResult('c1_1', 'b')]),
        ],
        fn (string $label): array => [namedAs($label, 'c1'), namedAs($label, 'c1_1')],
    ],
];

foreach ($pairedConversations as $case => [$conversation, $expected]) {
    it("sends each call under its own id and pairs each result in order: {$case}", function (string $label, string $mode) use ($conversation, $expected): void {
        $error = sendDuplicateIdRequest($label, $mode, $conversation($label));

        expect($error instanceof PrismException ? $error->errorCode() : null)->not->toBe('duplicate_tool_call_id')
            ->and(Http::recorded())->toHaveCount(1);
        $body = dupSentBody(0);

        expect(array_column(wireCalls($body), 0))->toBe($expected($label));
        expectPairedOnTheWire($body);
    })->with(duplicateIdProviders())->with(['text', 'stream']);
}

$ambiguousConversations = [
    'two calls with one id, one of them answered' => fn (string $label): array => [
        new UserMessage('go'),
        new AssistantMessage('', [dupCall('c1', 'a'), dupCall('c1', 'b')]),
        dupResults($label, [dupResult('c1', 'a'), dupResult('c2', 'x')]),
    ],
    'one call answered twice' => fn (string $label): array => [
        new UserMessage('go'),
        new AssistantMessage('', [dupCall('c1', 'a'), dupCall('c2', 'b')]),
        dupResults($label, [dupResult('c1', 'a'), dupResult('c1', 'a')]),
    ],
    'a result naming an earlier message\'s call' => fn (string $label): array => [
        new UserMessage('go'),
        new AssistantMessage('', [dupCall('c1', 'a')]),
        dupResults($label, [dupResult('c1', 'a')]),
        new AssistantMessage('', [dupCall('c2', 'b')]),
        dupResults($label, [dupResult('c2', 'b'), dupResult('c1', 'a')]),
    ],
];

foreach ($ambiguousConversations as $case => $conversation) {
    it("refuses before sending when pairing is ambiguous: {$case}", function (string $label, string $mode) use ($conversation): void {
        $error = sendDuplicateIdRequest($label, $mode, $conversation($label));

        Http::assertNothingSent();
        expect($error)->toBeInstanceOf(PrismException::class)
            ->and($error?->errorCode())->toBe('duplicate_tool_call_id')
            ->and($error?->getMessage())->toBe(DUPLICATE_ID_TEXT);
    })->with(duplicateIdProviders())->with(['text', 'stream']);
}

it('keeps every earlier request a byte-identical prefix of the next', function (string $label): void {
    $steps = [
        [new AssistantMessage('', [dupCall('0', 'a')]), dupResults($label, [dupResult('0', 'a')])],
        [new AssistantMessage('', [dupCall('0', 'b'), dupCall('0', 'c')]), dupResults($label, [dupResult('0', 'b'), dupResult('0', 'c')])],
        [new AssistantMessage('', [dupCall('0', 'd')]), dupResults($label, [dupResult('0', 'd')])],
    ];
    $bodies = [];

    foreach (range(1, count($steps)) as $k) {
        sendDuplicateIdRequest($label, 'text', [new UserMessage('go'), ...array_merge(...array_slice($steps, 0, $k))]);
        $body = dupSentBody(0);
        $rows = $body['messages'] ?? $body['input'] ?? null;
        $bodies[] = is_array($rows) && isset($rows['messages']) ? $rows['messages'] : $rows;
    }

    expect($bodies[0])->toBeArray();

    foreach (range(0, count($bodies) - 2) as $k) {
        expect(json_encode(array_slice($bodies[$k + 1], 0, count($bodies[$k]))))->toBe(json_encode($bodies[$k]));
    }
})->with(duplicateIdProviders());

it('sends long ids that share a prefix as they are, each result with its own call', function (string $label): void {
    $prefix = str_repeat('abcdefghi', 8);
    $ids = [$prefix.'1', $prefix.'2', substr($prefix, 0, 9).'x', substr($prefix, 0, 9).'y'];

    sendDuplicateIdRequest($label, 'text', [
        new UserMessage('go'),
        new AssistantMessage('', array_map(fn (string $id, int $i): ToolCall => dupCall($id, "q{$i}"), $ids, array_keys($ids))),
        dupResults($label, array_map(fn (string $id, int $i): ToolResult => dupResult($id, "q{$i}"), $ids, array_keys($ids))),
    ]);

    $body = dupSentBody(0);
    expect(array_column(wireCalls($body), 0))->toBe(array_map(fn (string $id): string => namedAs($label, $id), $ids));
    expectPairedOnTheWire($body);
})->with(duplicateIdProviders());

it('renames a Responses item id on its own, keeping fc_', function (): void {
    sendDuplicateIdRequest('openai', 'text', [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => 'a'], 'call_1'), new ToolCall('fc_1', 'probe', ['q' => 'b'], 'call_2')]),
        new ToolResultMessage([new ToolResult('fc_1', 'probe', [], 'ok a', 'call_1'), new ToolResult('fc_1', 'probe', [], 'ok b', 'call_2')]),
    ]);

    $calls = wireCalls(dupSentBody(0));
    expect(array_column($calls, 2))->toBe(['fc_1', 'fc_1_1'])
        ->and(array_column($calls, 0))->toBe(['call_1', 'call_2']);
    expectPairedOnTheWire(dupSentBody(0));
});

it('remaps replayed stored blocks and items that repeat a call', function (string $label): void {
    $replayed = match ($label) {
        'anthropic' => fn (string $q): AssistantMessage => new AssistantMessage('', [new ToolCall('toolu_1', 'probe', ['q' => $q])], ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'probe', 'input' => ['q' => $q]]]]),
        'openai' => fn (string $q): AssistantMessage => new AssistantMessage('', [new ToolCall('fc_1', 'probe', ['q' => $q], 'call_1')], ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'probe', 'arguments' => json_encode(['q' => $q]), 'status' => 'completed']]]),
    };
    $result = fn (string $q): ToolResultMessage => new ToolResultMessage([new ToolResult($label === 'openai' ? 'fc_1' : 'toolu_1', 'probe', [], 'ok '.$q, 'call_1')]);

    sendDuplicateIdRequest($label, 'text', [new UserMessage('go'), $replayed('a'), $result('a'), $replayed('b'), $result('b')]);

    expect(array_column(wireCalls(dupSentBody(0)), 0))->toBe($label === 'openai' ? ['call_1', 'call_1_1'] : ['toolu_1', 'toolu_1_1']);
    expectPairedOnTheWire(dupSentBody(0));
})->with(['anthropic', 'openai']);

/**
 * A first reply holding three calls that all carry the id "0", asking for a,
 * b and c, then a reply that ends the run.
 *
 * @return list<string>
 */
function zeroIdReplies(string $label): array
{
    $qs = ['a', 'b', 'c'];

    return match ($label) {
        'anthropic' => [
            (string) json_encode(['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => array_map(fn (string $q): array => ['type' => 'tool_use', 'id' => '0', 'name' => 'probe', 'input' => ['q' => $q]], $qs), 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
            (string) json_encode(['id' => 'm2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
        ],
        'openai' => [
            (string) json_encode(['id' => 'r1', 'model' => 'm', 'status' => 'completed', 'output' => array_map(fn (string $q): array => ['type' => 'function_call', 'id' => 'fc_0', 'call_id' => '0', 'name' => 'probe', 'arguments' => json_encode(['q' => $q]), 'status' => 'completed'], $qs), 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
            (string) json_encode(['id' => 'r2', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
        ],
        default => [
            (string) json_encode(['id' => 'c1', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => array_map(fn (string $q): array => ['id' => '0', 'type' => 'function', 'function' => ['name' => 'probe', 'arguments' => json_encode(['q' => $q])]], $qs)], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]),
            (string) json_encode(['id' => 'c2', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]),
        ],
    };
}

it("sends a reply that repeats one id under ids of its own through core's tool loop, each result with its own call", function (string $label, bool $concurrent): void {
    configureDuplicateIdProvider($label);
    [$first, $second] = zeroIdReplies($label);
    Http::fake(['*' => Http::sequence()->push($first)->push($second)]);
    $tool = Tool::as('probe')->for('Probe')->withStringParameter('q', 'Q')->using(fn (string $q): string => "ok {$q}");

    $response = Prism::text()->using($label, 'm')->withTools([$concurrent ? $tool->concurrent() : $tool])
        ->withMaxSteps(3)->withPrompt('go')->asText();

    expect($response->text)->toBe('done')
        ->and(Http::recorded())->toHaveCount(2);
    $body = dupSentBody(1);

    expect(array_column(wireCalls($body), 0))->toBe(['0', reusedWireId($label, '0', 1), reusedWireId($label, '0', 2)])
        ->and(array_column(wireCalls($body), 1))->toBe(['a', 'b', 'c']);
    expectPairedOnTheWire($body);
})->with(['anthropic', 'openai', 'xai', 'mistral', 'groq'])->with(['sequential' => false, 'concurrent' => true]);

it('sends the recorded xAI thread, "0" in every step, with distinct ids paired to their own calls', function (): void {
    configureDuplicateIdProvider('xai');
    $fixture = fn (int $n): string => (string) file_get_contents(__DIR__."/../Fixtures/xai/generate-text-with-multiple-tools-{$n}.json");
    Http::fake(['*' => Http::sequence()->push($fixture(1))->push($fixture(2))->push($fixture(3))]);

    $response = Prism::text()->using('xai', 'grok-beta')
        ->withTools([
            Tool::as('get_weather')->for('Weather')->withStringParameter('city', 'City')->using(fn (string $city): string => 'weather in '.$city),
            Tool::as('search_games')->for('Games')->withStringParameter('city', 'City')->using(fn (string $city): string => 'games in '.$city),
        ])
        ->withMaxSteps(4)->withPrompt('go')->asText();

    expect($response->steps)->toHaveCount(3)
        ->and(Http::recorded())->toHaveCount(3);
    $messages = dupSentBody(2)['messages'];
    $calls = array_values(array_filter($messages, fn (array $m): bool => isset($m['tool_calls'])));
    $results = array_values(array_filter($messages, fn (array $m): bool => ($m['role'] ?? null) === 'tool'));

    expect(array_map(fn (array $m): string => $m['tool_calls'][0]['id'], $calls))->toBe(['0', '0_1'])
        ->and(array_map(fn (array $m): string => $m['tool_calls'][0]['function']['name'], $calls))->toBe(['search_games', 'get_weather'])
        ->and(array_column($results, 'tool_call_id'))->toBe(['0', '0_1'])
        ->and(array_column($results, 'content'))->toBe(['games in Detroit', 'weather in Detroit']);
});

it('gives each Mistral call streamed without an id its own id, and each result its own call', function (): void {
    config()->set('prism.providers.mistral.api_key', 'fake');
    $sse = fn (array ...$chunks): string => implode('', array_map(fn (array $chunk): string => 'data: '.json_encode($chunk)."\n\n", $chunks))."data: [DONE]\n\n";
    $call = fn (int $index, string $q): array => ['index' => $index, 'type' => 'function', 'function' => ['name' => 'probe', 'arguments' => json_encode(['q' => $q])]];
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

    Http::fake(['*' => Http::sequence()
        ->push($sse(['id' => 'r1', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => [$call(0, 'a'), $call(1, 'b')]], 'finish_reason' => 'tool_calls']], 'usage' => $usage]), 200, ['Content-Type' => 'text/event-stream'])
        ->push($sse(['id' => 'r2', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => ['content' => 'done'], 'finish_reason' => 'stop']], 'usage' => $usage]), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $tool = Tool::as('probe')->for('Probe')->withStringParameter('q', 'Q')->using(fn (string $q): string => "ok {$q}");

    foreach (Prism::text()->using('mistral', 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->asStream() as $event) {
        // drain
    }

    expect(Http::recorded())->toHaveCount(2);
    $body = dupSentBody(1);
    $ids = array_column(wireCalls($body), 0);

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toMatch('/\A[a-zA-Z0-9]{9}\z/')
        ->and($ids[1])->toMatch('/\A[a-zA-Z0-9]{9}\z/');
    expectPairedOnTheWire($body);
});

describe('the final body, replayed content included', function (): void {
    it('sends a thread without a repeated id exactly as before', function (string $label): void {
        $golden = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-ids-pre-change-bodies.json'), true);

        sendDuplicateIdRequest($label, 'text', wireIdNoDuplicateConversation($label));

        expect(Http::recorded()->first()[0]->body())->toBe($golden[$label]);
    })->with(wireIdGoldenLabels());

    /**
     * Two turns replaying stored content: a signed thinking block and a call
     * whose input is an empty object, the second turn under $second.
     *
     * @return list<mixed>
     */
    function replayedTurns(string $label, string $second): array
    {
        $turn = fn (string $id): AssistantMessage => match ($label) {
            'anthropic' => new AssistantMessage('', [new ToolCall($id, 'probe', [])], ['content_blocks' => [
                ['type' => 'thinking', 'thinking' => 'Think.', 'signature' => 'sig-'.$id],
                ['type' => 'tool_use', 'id' => $id, 'name' => 'probe', 'input' => new stdClass],
            ]]),
            'openai' => new AssistantMessage('', [new ToolCall('fc_'.$id, 'probe', [], 'call_'.$id)], ['output_items' => [
                ['type' => 'reasoning', 'id' => 'rs_'.$id, 'summary' => []],
                ['type' => 'function_call', 'id' => 'fc_'.$id, 'call_id' => 'call_'.$id, 'name' => 'probe', 'arguments' => '{}', 'status' => 'completed'],
            ]]),
        };
        $result = fn (string $id): ToolResultMessage => new ToolResultMessage([new ToolResult($label === 'openai' ? 'fc_'.$id : $id, 'probe', [], 'ok '.$id, 'call_'.$id)]);

        return [new UserMessage('go'), $turn('t1'), $result('t1'), $turn($second), $result($second)];
    }

    it('renames only the repeated ids of replayed content, keeping every other byte, {} and the signed thinking block included', function (string $label): void {
        sendDuplicateIdRequest($label, 'text', replayedTurns($label, 'tz'));
        $control = Http::recorded()->first()[0]->body();
        sendDuplicateIdRequest($label, 'text', replayedTurns($label, 't1'));
        $sent = Http::recorded()->first()[0]->body();

        // The second turn's ids, renamed: the stored "t1" ids again, where the
        // control sent "tz" ones. The thinking block's own text and signature
        // are not ids and go out as stored.
        $renamed = match ($label) {
            'anthropic' => ['"tz"' => '"t1_1"', '"sig-tz"' => '"sig-t1"', '"ok tz"' => '"ok t1"'],
            'openai' => ['"fc_tz"' => '"fc_t1_1"', '"call_tz"' => '"call_t1_1"', '"rs_tz"' => '"rs_t1"', '"ok tz"' => '"ok t1"'],
        };

        expect($sent)->toBe(strtr($control, $renamed))
            ->and(substr_count($sent, '{}'))->toBe(substr_count($control, '{}'));
    })->with(['anthropic', 'openai']);

    it('remaps a replayed server tool call and its result, and pairs a paused turn\'s result with its call', function (): void {
        $server = fn (bool $withResult): AssistantMessage => new AssistantMessage('', [], ['content_blocks' => array_values(array_filter([
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
            $withResult ? ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []] : null,
        ]))]);
        $resultOnly = new AssistantMessage('', [], ['content_blocks' => [
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
            ['type' => 'text', 'text' => 'found'],
        ]]);

        sendDuplicateIdRequest('anthropic', 'text', [new UserMessage('go'), $server(true), new UserMessage('again'), $server(true)]);
        $ids = array_map(fn (array $block): string => $block['id'] ?? $block['tool_use_id'], array_merge(...array_map(
            fn (array $m): array => array_values(array_filter($m['content'], fn (array $b): bool => str_contains((string) $b['type'], 'tool'))),
            array_values(array_filter(dupSentBody(0)['messages'], fn (array $m): bool => $m['role'] === 'assistant')),
        )));
        expect($ids)->toBe(['srvtoolu_1', 'srvtoolu_1', 'srvtoolu_1_1', 'srvtoolu_1_1']);

        $error = sendDuplicateIdRequest('anthropic', 'text', [new UserMessage('go'), $server(false), $resultOnly]);
        expect($error instanceof PrismException ? $error->errorCode() : null)->not->toBe('duplicate_tool_call_id')
            ->and(Http::recorded())->toHaveCount(1);
    });
});
