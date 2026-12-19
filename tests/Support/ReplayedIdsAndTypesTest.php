<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Support\StoredContentTypes;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| Replayed types and ids are read one way only
|--------------------------------------------------------------------------
|
| A stored block's type decides which checks apply to it (a `*_tool_result`
| has its tool output stripped of marks), and an id decides what a call or
| result is paired with. A type that a lenient decoder reads as a structural
| type, or an id that is not well-formed UTF-8, would be read differently by
| the provider than by these checks, so both are refused before anything is
| sent. These tests enter where a caller enters and count the requests.
|
*/

const G521_UNREPLAYABLE = 'Stored provider content in this request could be read as something other than what was checked (a key differing from another only in case or form, a type that is not one plain lower-case name, or a block or item that does not belong where it is), so it was not sent.';

const G521_INVALID_ID = 'A tool call or tool result in this request has an id that is not a string, or is empty where an id is required, so it could not be paired.';

beforeEach(function (): void {
    // An OpenAI-compatible gateway speaks Chat Completions: OpenAI's other map.
    config()->set('prism.providers.compat-gateway', ['driver' => 'openai-compatible', 'url' => 'https://gateway.example.com/v1', 'api_key' => 'k']);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => 'probe'], 500)]);
});

/** Runs $send and returns the PrismException it threw, or null; the request count is checked by the caller. */
function replayedIdsRefusal(callable $send): ?PrismException
{
    try {
        $send();
    } catch (PrismException $e) {
        return $e;
    }

    return null;
}

/** @param  array<int, mixed>  $messages */
function replayedIdsSend(string $provider, array $messages, bool $stream = false): void
{
    $pending = Prism::text()->using($provider, 'test-model')->withMessages($messages);

    if ($stream) {
        foreach ($pending->asStream() as $event) {
            // drain
        }

        return;
    }

    $pending->asText();
}

/** An assistant turn replaying one stored Anthropic block, then a user turn. */
function replayedIdsStoredBlock(array $block): array
{
    return [
        new UserMessage('q'),
        new AssistantMessage('', additionalContent: ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
            $block,
            ['type' => 'text', 'text' => 'done'],
        ]]),
        new UserMessage('next'),
    ];
}

dataset('variant types', [
    'mixed case' => ['Web_Search_Tool_Result'],
    'bidi override' => ["web\u{202E}_tool_result"],
    'quote and newline' => ["x\"\n_tool_result"],
    'hyphen' => ['web-search_tool_result'],
]);

it('refuses a replayed Anthropic block whose type is not one plain lower-case name, sending nothing', function (string $type, bool $stream): void {
    $e = replayedIdsRefusal(fn () => replayedIdsSend('anthropic', replayedIdsStoredBlock([
        'type' => $type,
        'tool_use_id' => 'srvtoolu_1',
        'content' => [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]],
    ]), $stream));

    expect($e)->toBeInstanceOf(PrismException::class);
    expect($e->errorCode())->toBe('unreplayable_stored_content');
    expect($e->getMessage())->toBe(G521_UNREPLAYABLE);
    expect(Http::recorded())->toHaveCount(0);
})->with('variant types')->with(['text' => false, 'stream' => true]);

it('refuses the same variant types on a stored provider tool result and a stored thinking block', function (string $type): void {
    $viaResults = replayedIdsRefusal(fn () => replayedIdsSend('anthropic', [
        new UserMessage('q'),
        new AssistantMessage('a', additionalContent: ['provider_tool_results' => [
            ['type' => $type, 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ]]),
        new UserMessage('next'),
    ]));
    $viaThinking = replayedIdsRefusal(fn () => replayedIdsSend('anthropic', [
        new UserMessage('q'),
        new AssistantMessage('a', additionalContent: ['thinking_blocks' => [
            ['type' => $type, 'thinking' => 't', 'signature' => 's'],
        ]]),
        new UserMessage('next'),
    ]));

    expect($viaResults?->errorCode())->toBe('unreplayable_stored_content');
    expect($viaThinking?->errorCode())->toBe('unreplayable_stored_content');
    expect(Http::recorded())->toHaveCount(0);
})->with('variant types');

it('refuses a stored block with no type, a non-string type, or a structural variant that is plain lower case', function (mixed $type): void {
    $block = ['tool_use_id' => 'srvtoolu_1', 'content' => []];
    if ($type !== 'absent') {
        $block['type'] = $type;
    }

    $e = replayedIdsRefusal(fn () => replayedIdsSend('anthropic', replayedIdsStoredBlock($block)));

    expect($e?->errorCode())->toBe('unreplayable_stored_content');
    expect(Http::recorded())->toHaveCount(0);
})->with([
    'absent' => ['absent'],
    'integer' => [1],
    'tooluse' => ['tooluse'],
    'web_searchtool_result' => ['web_searchtoolresult'],
    'servertool_use' => ['servertool_use'],
    'functioncall' => ['functioncall'],
]);

it('sends a stored server tool result with a plain type (positive control)', function (): void {
    replayedIdsRefusal(fn () => replayedIdsSend('anthropic', replayedIdsStoredBlock([
        'type' => 'web_search_tool_result',
        'tool_use_id' => 'srvtoolu_1',
        'content' => [],
    ])));

    expect(Http::recorded())->toHaveCount(1);
    expect((string) Http::recorded()[0][0]->body())->toContain('"web_search_tool_result"');
});

it('reads types exactly as prism-ts does', function (): void {
    foreach (['text', 'thinking', 'redacted_thinking', 'tool_use', 'server_tool_use', 'web_search_tool_result', 'mcp_tool_result', 'my_custom_tool_result', 'fallback', 'a1', 'function_callout'] as $type) {
        expect(StoredContentTypes::isUnambiguous($type))->toBeTrue($type);
    }
    foreach (['', '1abc', '_x', 'Text', ' text', 'text ', 'a-b', 'tooluse', 'toolresult', 'tool_useX', 'my_customtool_result', 'xtool_use', 'function_call_out_put', 'mcptool_use', "text\0"] as $type) {
        expect(StoredContentTypes::isUnambiguous($type))->toBeFalse(json_encode($type));
    }
    foreach ([null, 1, 1.5, true, [], new \stdClass] as $type) {
        expect(StoredContentTypes::isUnambiguous($type))->toBeFalse();
    }
});

/*
| Ids that are not well-formed UTF-8
*/

dataset('ill-formed ids', [
    'truncated two-byte' => ["a\xC3(b"],
    'encoded surrogate' => ["a\xED\xA0\x80b"],
    'overlong slash' => ["a\xC0\xAFb"],
    'beyond U+10FFFF' => ["a\xF4\x90\x80\x80b"],
    'lone continuation' => ["a\x80b"],
    'cut at the end' => ["ab\xE2\x82"],
]);

/** The paths an id reaches the wire by, per provider: [provider, messages]. */
function replayedIdsIdPaths(string $id): array
{
    $callAndResult = fn (string $callId, string $resultId): array => [
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall($callId, 'search', ['q' => 'x'], $resultId)]),
        new ToolResultMessage([new ToolResult($resultId, 'search', ['q' => 'x'], 'ok', $resultId)]),
    ];

    return [
        'anthropic call id' => ['anthropic', $callAndResult($id, 'ok_1')],
        'anthropic result id' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('ok_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult($id, 'search', ['q' => 'x'], 'ok')]),
        ]],
        'anthropic replayed block id' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('', additionalContent: ['content_blocks' => [
                ['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_search', 'input' => ['query' => 'x']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
            ]]),
            new UserMessage('next'),
        ]],
        'anthropic replayed tool_use_id' => ['anthropic', replayedIdsStoredBlock(['type' => 'web_search_tool_result', 'tool_use_id' => $id, 'content' => []])],
        'anthropic provider tool call id' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: ['provider_tool_calls' => [['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_search', 'input' => '{}']]]),
            new UserMessage('next'),
        ]],
        'openai call id' => ['openai', $callAndResult($id, 'ok_1')],
        'openai result id' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('fc_1', 'search', ['q' => 'x'], 'call_1')]),
            new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], 'ok', $id)]),
        ]],
        'openai call result id' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('fc_1', 'search', ['q' => 'x'], $id)]),
            new ToolResultMessage([new ToolResult('fc_1', 'search', ['q' => 'x'], 'ok', $id)]),
        ]],
        'openai reasoning id' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('fc_1', 'search', ['q' => 'x'], 'call_1', reasoningId: $id)]),
            new ToolResultMessage([new ToolResult('fc_1', 'search', ['q' => 'x'], 'ok', 'call_1')]),
        ]],
        'openai replayed call_id' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('fc_1', 'search', '{}', $id)], ['output_items' => [
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => $id, 'name' => 'search', 'arguments' => '{}'],
            ]]),
            new ToolResultMessage([new ToolResult('fc_1', 'search', [], 'ok', $id)]),
            new UserMessage('next'),
        ]],
        'openai replayed item id' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', additionalContent: ['output_items' => [
                ['type' => 'reasoning', 'id' => $id, 'summary' => []],
            ]]),
            new UserMessage('next'),
        ]],
        'chat completions call id' => ['compat-gateway', $callAndResult($id, 'ok_1')],
        'chat completions result id' => ['compat-gateway', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('ok_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult($id, 'search', ['q' => 'x'], 'ok')]),
        ]],
        'mistral call id' => ['mistral', $callAndResult($id, 'ok_1')],
        'mistral result id' => ['mistral', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('ok_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult($id, 'search', ['q' => 'x'], 'ok')]),
        ]],
    ];
}

it('refuses an id that is not well-formed UTF-8 on every path, sending nothing', function (string $id): void {
    foreach (replayedIdsIdPaths($id) as $path => [$provider, $messages]) {
        foreach ([false, true] as $stream) {
            $e = replayedIdsRefusal(fn () => replayedIdsSend($provider, $messages, $stream));

            expect($e)->toBeInstanceOf(PrismException::class, $path);
            expect($e->errorCode())->toBe('invalid_tool_call_id', $path.': '.$e->getMessage());
            expect($e->getMessage())->toBe(G521_INVALID_ID);
            expect(Http::recorded())->toHaveCount(0, $path);
        }
    }
})->with('ill-formed ids');

it('sends well-formed ids on every path (positive control)', function (): void {
    $id = "call_\u{00E9}\u{20AC}\u{1F600}_\u{10FFFF}";

    foreach (replayedIdsIdPaths($id) as $path => [$provider, $messages]) {
        $before = count(Http::recorded());
        $e = replayedIdsRefusal(fn () => replayedIdsSend($provider, $messages));

        expect($e?->errorCode())->not->toBe('invalid_tool_call_id', $path);
        expect(count(Http::recorded()) - $before)->toBe(1, $path);
    }
});

it('scans UTF-8 by the well-formed byte sequences of the Unicode standard', function (): void {
    foreach (['', 'abc', "\u{0080}", "\u{07FF}", "\u{0800}", "\u{D7FF}", "\u{E000}", "\u{FFFF}", "\u{10000}", "\u{10FFFF}", "\0"] as $value) {
        expect(ToolCallIds::isWellFormedUtf8($value))->toBeTrue(bin2hex($value));
    }
    foreach (["\xC0\x80", "\xC1\xBF", "\xE0\x80\x80", "\xE0\x9F\xBF", "\xED\xA0\x80", "\xED\xBF\xBF", "\xF0\x80\x80\x80", "\xF0\x8F\xBF\xBF", "\xF4\x90\x80\x80", "\xF5\x80\x80\x80", "\xFF", "\x80", "\xC2", "\xE2\x82", "\xF0\x9F\x98", "\xC2\x41", "\xE2\x41\x82"] as $value) {
        expect(ToolCallIds::isWellFormedUtf8($value))->toBeFalse(bin2hex($value));
    }
    // Agrees with mbstring on every two-byte string.
    $disagree = [];
    for ($a = 0; $a < 256; $a++) {
        for ($b = 0; $b < 256; $b++) {
            $value = chr($a).chr($b);
            if (ToolCallIds::isWellFormedUtf8($value) !== mb_check_encoding($value, 'UTF-8')) {
                $disagree[] = bin2hex($value);
            }
        }
    }
    expect($disagree)->toBe([]);
});

/*
| A variant type ahead of a fallback marker
|
| ContentBlocks reads result ids by type to decide which server tool use a
| fallback keeps. That read runs before the type check, but it never drops a
| variant block: the variant is kept, then refused.
*/

it('refuses a variant type ahead of a fallback marker, sending nothing', function (array $blocks): void {
    $e = replayedIdsRefusal(fn () => replayedIdsSend('anthropic', [
        new UserMessage('q'),
        new AssistantMessage('', additionalContent: ['content_blocks' => $blocks]),
        new UserMessage('next'),
    ]));

    expect($e?->errorCode())->toBe('unreplayable_stored_content');
    expect(Http::recorded())->toHaveCount(0);
})->with([
    'variant result answering a server tool use' => [[
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'Web_Search_Tool_Result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ['type' => 'fallback'],
        ['type' => 'text', 'text' => 'done'],
    ]],
    'variant thinking' => [[
        ['type' => 'Thinking', 'thinking' => 't', 'signature' => 's'],
        ['type' => 'fallback'],
        ['type' => 'text', 'text' => 'done'],
    ]],
    'variant server tool use' => [[
        ['type' => 'Server_Tool_Use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'fallback'],
        ['type' => 'text', 'text' => 'done'],
    ]],
    'hyphenated tool use' => [[
        ['type' => 'tool-use', 'id' => 'toolu_1', 'name' => 'search', 'input' => []],
        ['type' => 'fallback'],
        ['type' => 'text', 'text' => 'done'],
    ]],
]);

/*
| Keys read one way only
|
| The predicate shared with prism-ts and prism-py (no NFKC): a key holding a
| non-ASCII byte is refused; two keys equal once A-Z is lower-cased are
| refused; a key whose A-Z lower-cased form is a structural key without being
| it is refused. Checked on every object the mappers read by key.
*/

/** @return array<string, array{0: array<array-key, mixed>, 1: bool}> */
function replayedIdsKeyVectors(): array
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/stored-content-keys.json'), true, 512, JSON_THROW_ON_ERROR);
    $vectors = [];
    foreach ($fixture['vectors'] as $vector) {
        $object = [];
        foreach ($vector['keys'] as $key) {
            $object[$key] = 'v';
        }
        $vectors[$vector['why']] = [$object, $vector['refused']];
    }

    return $vectors;
}

it('reads keys by the shared predicate in the fixture', function (): void {
    $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/stored-content-keys.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($fixture['structural'])->toBe(StoredContentTypes::STRUCTURAL_KEYS);
    // The positions this file drives a request through, one per stored list.
    expect($fixture['positions']['php'])->toBe([
        'anthropic' => ['content_blocks', 'thinking_blocks', 'provider_tool_calls', 'provider_tool_results'],
        'openai' => ['output_items'],
    ]);
    foreach (replayedIdsKeyVectors() as $why => [$object, $refused]) {
        expect(StoredContentTypes::hasUnambiguousKeys($object))->toBe(! $refused, $why);
    }
});

/** Each position a replayed object's keys are read at, holding $extra beside a valid object. */
function replayedIdsKeyPositions(array $extra): array
{
    $server = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];

    return [
        'anthropic content block' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('', additionalContent: ['content_blocks' => [$server + $extra, ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]]]),
            new UserMessage('next'),
        ]],
        'anthropic content block dropped before a fallback' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('', additionalContent: ['content_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's'] + $extra, ['type' => 'fallback'], ['type' => 'text', 'text' => 'done']]]),
            new UserMessage('next'),
        ]],
        'anthropic thinking block' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: ['thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's'] + $extra]]),
            new UserMessage('next'),
        ]],
        'anthropic provider tool call' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: ['provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{}'] + $extra]]),
            new UserMessage('next'),
        ]],
        'anthropic provider tool result' => ['anthropic', [
            new UserMessage('q'),
            new AssistantMessage('a', additionalContent: ['provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []] + $extra]]),
            new UserMessage('next'),
        ]],
        'openai output item' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('fc_1', 'search', '{}', 'call_1')], ['output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'search', 'arguments' => '{}'] + $extra]]),
            new ToolResultMessage([new ToolResult('fc_1', 'search', [], 'ok', 'call_1')]),
        ]],
        'openai output item that is not replayed' => ['openai', [
            new UserMessage('q'),
            new AssistantMessage('', additionalContent: ['output_items' => [['type' => 'web_search_call', 'id' => 'ws_1'] + $extra, ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'a']]]]]),
            new UserMessage('next'),
        ]],
    ];
}

it('refuses a replayed object whose keys read more than one way, at every position, sending nothing', function (array $extra): void {
    foreach (replayedIdsKeyPositions($extra) as $position => [$provider, $messages]) {
        foreach ([false, true] as $stream) {
            $e = replayedIdsRefusal(fn () => replayedIdsSend($provider, $messages, $stream));

            expect($e?->errorCode())->toBe('unreplayable_stored_content', $position);
            expect($e?->getMessage())->toBe(G521_UNREPLAYABLE);
            expect(Http::recorded())->toHaveCount(0, $position);
        }
    }
})->with([
    'upper-case structural key' => [['ID' => 'x']],
    'mixed-case structural key' => [['Call_Id' => 'x']],
    'structural key shadowed in a different case' => [['Type' => 'tool_use']],
    'non-ASCII key' => [["na\u{00EF}ve" => 'x']],
    'fullwidth key NFKC would fold to id' => [["\u{FF49}\u{FF44}" => 'x']],
    'two keys equal after case-folding' => [['extra' => 1, 'EXTRA' => 2]],
]);

it('sends replayed objects whose keys are plain, at every position (positive control)', function (): void {
    foreach (replayedIdsKeyPositions(['extra_note' => 'x']) as $position => [$provider, $messages]) {
        $before = count(Http::recorded());
        $e = replayedIdsRefusal(fn () => replayedIdsSend($provider, $messages));

        expect($e?->errorCode())->not->toBe('unreplayable_stored_content', $position);
        expect(count(Http::recorded()) - $before)->toBe(1, $position);
    }
});
