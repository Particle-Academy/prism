<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use ArrayObject;
use DateTimeImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| Anthropic breakpoint budget and TTL ordering, judged on the wire
|--------------------------------------------------------------------------
|
| Each test enters through Prism with a faked HTTP layer and reads only the
| body that was sent (or that nothing was). The oracle restates Anthropic's
| rules, not this package's algorithm: at most four marks, no 1h after a 5m,
| no automatic TTL that differs from an explicit mark on the last block.
|
*/

const BUDGET_MODEL = 'claude-opus-5-5';

function fakeAnthropicOk(): void
{
    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::response([
        'id' => 'msg_budget',
        'type' => 'message',
        'role' => 'assistant',
        'model' => BUDGET_MODEL,
        'content' => [['type' => 'text', 'text' => '{"value":"ok"}']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ])]);
}

function fakeAnthropicStream(): void
{
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_budget', 'model' => BUDGET_MODEL, 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'ok']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]],
        ['type' => 'message_stop'],
    ];
    $sse = implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events));

    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
}

/** The one body sent to Anthropic. */
function sentBody(): array
{
    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(1);

    /** @var ClientRequest $request */
    $request = $recorded[0][0];

    return $request->data();
}

/**
 * Every cache mark in the body, in render order, as [location, ttl].
 * Read independently of the implementation: structural positions only.
 *
 * @return list<array{0: string, 1: string}>
 */
function wireMarks(array $body): array
{
    $marks = [];

    foreach (['tools', 'system'] as $section) {
        foreach ($body[$section] ?? [] as $i => $block) {
            if (isset($block['cache_control'])) {
                $marks[] = ["{$section}.{$i}", $block['cache_control']['ttl'] ?? '5m'];
            }
        }
    }

    foreach ($body['messages'] ?? [] as $m => $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $b => $block) {
            if (isset($block['cache_control'])) {
                $marks[] = ["messages.{$m}.content.{$b}", $block['cache_control']['ttl'] ?? '5m'];
            }
        }
    }

    if (isset($body['cache_control'])) {
        $marks[] = ['cache_control', $body['cache_control']['ttl'] ?? '5m'];
    }

    return $marks;
}

/** Anthropic's own rules, restated: the body would not be a 400. */
function expectAcceptableToAnthropic(array $body): void
{
    $marks = wireMarks($body);

    expect(count($marks))->toBeLessThanOrEqual(4);

    $seenShort = false;
    foreach ($marks as [, $ttl]) {
        if ($ttl === '5m') {
            $seenShort = true;
        }

        expect($seenShort && $ttl === '1h')->toBeFalse('a 1h mark follows a 5m mark');
    }

    expect(json_encode($body) ?: '')->not->toContain('prism_derived');
}

function explicit(string $text, ?string $ttl = null): UserMessage
{
    return (new UserMessage($text))->withProviderOptions(array_filter(['cacheType' => 'ephemeral', 'cacheTtl' => $ttl]));
}

it('refuses five explicit marks before sending anything', function (): void {
    fakeAnthropicOk();

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'), new AssistantMessage('4'),
            explicit('e'),
        ])
        ->asText())->toThrow(PrismException::class, 'at most 4');

    Http::assertNothingSent();
});

it('gives up the derived mark when four explicit marks are already placed', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            (new AssistantMessage('stable reply'))->withCacheHint(CacheStability::Stable),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe([
        'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
    ]);
});

it('gives up the automatic mark before the derived one', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            (new AssistantMessage('stable reply'))->withCacheHint(CacheStability::Stable),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect($body)->not->toHaveKey('cache_control')
        ->and(array_column(wireMarks($body), 0))->toContain('messages.5.content.0');
});

it('drops a derived 1h mark that would follow an explicit 5m system mark', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral'])])
        ->withMessages([
            (new UserMessage('manual'))->withCacheHint(CacheStability::Stable, ttl: '1h'),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(wireMarks($body))->toBe([['system.0', '5m']]);
});

it('refuses an explicit 1h mark after an explicit 5m mark', function (): void {
    fakeAnthropicOk();

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral'])])
        ->withMessages([explicit('manual', '1h'), new AssistantMessage('ok'), new UserMessage('q')])
        ->asText())->toThrow(PrismException::class, 'longer cache TTLs before shorter');

    Http::assertNothingSent();
});

it('drops the automatic mark when the last block carries a different explicit TTL', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([new UserMessage('a'), new AssistantMessage('b'), explicit('last', '1h')])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect($body)->not->toHaveKey('cache_control');
});

it('drops an automatic 1h mark that would follow an explicit 5m mark', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral'])])
        ->withMessages([new UserMessage('a')])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect($body)->not->toHaveKey('cache_control');
});

it('keeps an automatic mark that breaks no rule', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral', 'cacheTtl' => '1h'])])
        ->withMessages([new UserMessage('a')])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(wireMarks($body))->toBe([['system.0', '1h'], ['cache_control', '5m']]);
});

it('neither counts nor strips a cache_control key inside tool-call input', function (): void {
    fakeAnthropicOk();

    $hostileInput = ['cache_control' => ['type' => 'ephemeral'], 'nested' => ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]];

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', $hostileInput)]),
            explicit('d'),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(json_encode($body['messages'][5]['content'][0]['input']))->toBe(json_encode($hostileInput));
});

it('merges a derived mark with the caller\'s marks instead of standing aside', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('manual'),
            (new UserMessage('also stable'))->withCacheHint(CacheStability::Stable),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe(['messages.0.content.0', 'messages.1.content.0']);
});

it('translates a hint TTL into Anthropic\'s two lifetimes', function (string $ttl, string $expected): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            (new UserMessage('manual'))->withCacheHint(CacheStability::Stable, ttl: $ttl),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(wireMarks($body))->toBe([['messages.0.content.0', $expected]])
        ->and(array_key_exists('ttl', $body['messages'][0]['content'][0]['cache_control']))->toBe($expected === '1h');
})->with([
    'seconds, an hour' => ['3600', '1h'],
    'hours' => ['1h', '1h'],
    'five minutes in seconds' => ['300', '5m'],
    'five minutes' => ['5m', '5m'],
    'unparseable' => ['soon', '5m'],
]);

it('places the system mark from a stability hint on a system prompt', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([
            (new SystemMessage('mode prompt'))->withCacheHint(CacheStability::Stable, ttl: '1h'),
            (new SystemMessage('skills'))->withCacheHint(CacheStability::Stable),
            (new SystemMessage('today'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withPrompt('hi')
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(wireMarks($body))->toBe([['system.1', '5m']]);
});

it('does not add a system mark where the caller already placed one', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([
            (new SystemMessage('core'))->withCacheHint(CacheStability::Stable)->withProviderOptions(['cacheType' => 'ephemeral', 'cacheTtl' => '1h']),
        ])
        ->withPrompt('hi')
        ->asText();

    expect(wireMarks(sentBody()))->toBe([['system.0', '1h']]);
});

it('enforces the budget on a structured request', function (): void {
    fakeAnthropicOk();

    expect(fn () => Prism::structured()
        ->using('anthropic', BUDGET_MODEL)
        ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']))
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'), new AssistantMessage('4'),
            explicit('e'),
        ])
        ->asStructured())->toThrow(PrismException::class, 'at most 4');

    Http::assertNothingSent();
});

it('enforces the budget on a streamed request, counting tool marks', function (): void {
    fakeAnthropicStream();

    $tool = (new Tool)->as('search')->for('Search')->withStringParameter('q', 'Query')->using(fn (): string => 'r')
        ->withProviderOptions(['cacheType' => 'ephemeral']);

    foreach (Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withTools([$tool])
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            (new AssistantMessage('stable'))->withCacheHint(CacheStability::Stable),
            (new UserMessage('q'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->asStream() as $ignored) {
        // Drain.
    }

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe([
        'tools.0', 'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0',
    ]);
});

it('does not read a tool parameter named cache_control as a mark', function (): void {
    fakeAnthropicOk();

    $tool = (new Tool)->as('configure')->for('Configure caching')
        ->withStringParameter('cache_control', 'A parameter that happens to share the name')
        ->using(fn (string $cache_control): string => 'ok');

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withTools([$tool])
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect($body['tools'][0]['input_schema']['properties'])->toHaveKey('cache_control')
        ->and(wireMarks($body))->toHaveCount(4);
});

it('names its refusals with the shared error code', function (): void {
    fakeAnthropicOk();

    $five = fn () => Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        explicit('a'), new AssistantMessage('1'), explicit('b'), new AssistantMessage('2'),
        explicit('c'), new AssistantMessage('3'), explicit('d'), new AssistantMessage('4'), explicit('e'),
    ])->asText();

    $order = fn () => Prism::text()->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral'])])
        ->withMessages([explicit('manual', '1h'), new AssistantMessage('ok'), new UserMessage('q')])->asText();

    foreach ([$five, $order] as $attempt) {
        try {
            $attempt();
            $this->fail('expected a refusal');
        } catch (PrismException $e) {
            expect($e->errorCode())->toBe('cache_breakpoint_conflict')
                ->and(json_encode($e) ?: '')->toContain('"error_code":"cache_breakpoint_conflict"');
        }
    }

    Http::assertNothingSent();
});

it('gives up the latest derived mark first when two are over budget', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([
            (new SystemMessage('core'))->withCacheHint(CacheStability::Stable),
            (new SystemMessage('today'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            (new AssistantMessage('stable reply'))->withCacheHint(CacheStability::Stable),
            (new UserMessage('question'))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe([
        'system.0', 'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0',
    ]);
});

/** Every cache_control anywhere inside a tool_result block's content. */
function nestedToolOutputMarks(array $body): int
{
    $found = 0;

    foreach ($body['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result' && is_array($block['content'] ?? null)) {
                $found += substr_count(json_encode($block['content']) ?: '', '"cache_control"');
            }
        }
    }

    return $found;
}

it('never lets tool output place a breakpoint, however many marks it carries', function (): void {
    fakeAnthropicOk();
    Log::spy();

    // Six marks a tool returned, one imitating an internal tag. With the
    // caller's four this would be ten breakpoints if any of them counted.
    $toolOutput = array_map(fn (int $i): array => [
        'type' => 'text',
        'text' => "part {$i}",
        'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h', 'prism_derived_mark' => true],
    ], range(1, 6));

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $toolOutput)]),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(nestedToolOutputMarks($body))->toBe(0)
        ->and(array_column(wireMarks($body), 0))->toBe([
            'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
        ])
        ->and(array_column($body['messages'][8]['content'][0]['content'], 'text'))->toBe(['part 1', 'part 2', 'part 3', 'part 4', 'part 5', 'part 6']);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Prism: dropped 6 tool_output cache breakpoint(s) from "tool_result" "call_1" (tool output is data and never places a breakpoint).');
});

it('removes a mark from a single tool output block returned as an object', function (): void {
    fakeAnthropicOk();
    Log::spy();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], ['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']])]),
        ])
        ->asText();

    $body = sentBody();
    expect(nestedToolOutputMarks($body))->toBe(0)
        ->and($body['messages'][2]['content'][0]['content'])->toBe(['type' => 'text', 'text' => 'r']);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "call_1" (tool output is data and never places a breakpoint).');
});

it('keeps the caller\'s own mark on a tool result, and still refuses a fifth caller mark', function (): void {
    fakeAnthropicOk();
    $toolOutput = [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]];
    $callerMarked = fn (): ToolResultMessage => (new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $toolOutput)]))
        ->withProviderOptions(['cacheType' => 'ephemeral']);

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            $callerMarked(),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe([
        'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
    ])
        ->and(nestedToolOutputMarks($body))->toBe(0);

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            $callerMarked(),
        ])
        ->asText())->toThrow(PrismException::class, 'at most 4');
});

/** A stored server tool result whose output, and the block itself, carry marks. */
function markedServerToolResult(int $marks): array
{
    return [
        'type' => 'web_search_tool_result',
        'tool_use_id' => 'srvtoolu_1',
        'cache_control' => ['type' => 'ephemeral'],
        'content' => array_map(fn (int $i): array => [
            'type' => 'web_search_result',
            'url' => "https://example.test/{$i}",
            'title' => "result {$i}",
            'encrypted_content' => 'enc',
            'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h'],
        ], range(1, $marks)),
    ];
}

it('never lets replayed server tool output place a breakpoint, on either replay path', function (string $path): void {
    fakeAnthropicOk();
    $call = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    $result = markedServerToolResult(5);

    $stored = $path === 'content_blocks'
        ? new AssistantMessage('found it', additionalContent: ['content_blocks' => [$call, $result, ['type' => 'text', 'text' => 'found it']]])
        : new AssistantMessage('found it', additionalContent: [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}']],
            'provider_tool_results' => [$result],
        ]);

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            $stored,
            new UserMessage('next'),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(substr_count(json_encode($body['messages'][7]) ?: '', '"cache_control"'))->toBe(0)
        ->and(array_column(wireMarks($body), 0))->toBe([
            'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
        ])
        ->and(array_column(array_column(array_column($body['messages'][7]['content'], 'content'), 0), 'url'))->toContain('https://example.test/1');
})->with(['content_blocks', 'provider_tool_results']);

it('keeps the caller\'s own mark on a replayed turn that ends in a server tool result', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            new UserMessage('search'),
            (new AssistantMessage('', additionalContent: ['content_blocks' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
                markedServerToolResult(2),
            ]]))->withProviderOptions(['cacheType' => 'ephemeral']),
            new UserMessage('next'),
        ])
        ->asText();

    $body = sentBody();
    expect(wireMarks($body))->toBe([['messages.1.content.1', '5m']])
        ->and(substr_count(json_encode($body['messages'][1]['content'][1]['content']) ?: '', '"cache_control"'))->toBe(0);
});

it('sends a local tool\'s output as text, so a mark spelled inside it is never a breakpoint', function (): void {
    $spelled = json_encode([['type' => 'text', 'text' => 'x', 'cache_control' => ['type' => 'ephemeral']]]);
    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push(['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => BUDGET_MODEL, 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'x']]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])
        ->push(['id' => 'm2', 'type' => 'message', 'role' => 'assistant', 'model' => BUDGET_MODEL, 'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);

    $tool = (new Tool)->as('lookup')->for('Lookup')->withStringParameter('q', 'Query')->using(fn (string $q): string => $spelled);

    Prism::text()->using('anthropic', BUDGET_MODEL)->withTools([$tool])->withMaxSteps(3)
        ->withMessages([explicit('a'), new AssistantMessage('1'), explicit('b'), new AssistantMessage('2'), explicit('c'), new AssistantMessage('3'), explicit('d')])
        ->asText();

    $second = Http::recorded()[1][0]->data();
    $toolResult = end($second['messages'])['content'][0];

    expect($toolResult['type'])->toBe('tool_result')
        ->and($toolResult['content'])->toBe($spelled)
        ->and(wireMarks($second))->toHaveCount(4);
});

it('strips tool output from a copy, leaving the caller\'s stored result untouched', function (): void {
    fakeAnthropicOk();
    $stored = new ToolResult('call_1', 'search', ['q' => 'x'], [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]]);

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
        new ToolResultMessage([$stored]),
    ])->asText();

    expect(nestedToolOutputMarks(sentBody()))->toBe(0)
        ->and($stored->result[0]['cache_control'])->toBe(['type' => 'ephemeral']);
});

it('strips a mark however deeply tool output nests it', function (): void {
    fakeAnthropicOk();
    $deep = ['type' => 'text', 'text' => 'leaf', 'cache_control' => ['type' => 'ephemeral']];
    for ($i = 0; $i < 200; $i++) {
        $deep = ['type' => 'search_result', 'content' => [$deep]];
    }

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], [$deep])]),
    ])->asText();

    $sent = Http::recorded()[0][0]->body();
    expect(substr_count((string) $sent, 'cache_control'))->toBe(0)
        ->and(substr_count((string) $sent, 'leaf'))->toBe(1);
});

it('reports each mark stripped from replayed server tool output, with its place', function (): void {
    fakeAnthropicOk();
    Log::spy();

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('search'),
        new AssistantMessage('', additionalContent: ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
            markedServerToolResult(2),
        ]]),
        new UserMessage('next'),
    ])->asText();

    $reported = [];
    Log::shouldHaveReceived('warning')->withArgs(function (string $message) use (&$reported): bool {
        $reported[] = $message;

        return true;
    });
    sort($reported);

    expect($reported)->toBe([
        'Prism: dropped 3 tool_output cache breakpoint(s) from "web_search_tool_result" "srvtoolu_1" (tool output is data and never places a breakpoint).',
    ]);
});

it('keeps a caller mark on the block a hint selects explicit, so a fifth mark is refused, never dropped', function (): void {
    fakeAnthropicOk();

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'), new AssistantMessage('4'),
            explicit('e')->withCacheHint(CacheStability::Stable),
            (new AssistantMessage('reply'))->withCacheHint(CacheStability::Volatile),
            new UserMessage('next'),
        ])
        ->asText())->toThrow(PrismException::class, 'at most 4');

    Http::assertNothingSent();
});

it('keeps tool_result_cache_type explicit when it lands on the block a hint selects', function (): void {
    fakeAnthropicOk();

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            (new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], 'r')]))->withCacheHint(CacheStability::Stable),
            (new UserMessage('next'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withProviderOptions(['tool_result_cache_type' => 'ephemeral'])
        ->asText())->toThrow(PrismException::class, 'at most 4');

    Http::assertNothingSent();
});

it('gives up a derived system mark rather than refuse four explicit message marks', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withSystemPrompts([
            (new SystemMessage('core'))->withCacheHint(CacheStability::Stable),
            (new SystemMessage('today'))->withCacheHint(CacheStability::Volatile),
        ])
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect(array_column(wireMarks($body), 0))->toBe([
        'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
    ]);
});

it('judges the automatic mark against the last block that can carry one', function (): void {
    fakeAnthropicOk();

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            new UserMessage('q'),
            (new AssistantMessage('partial', additionalContent: ['content_blocks' => [
                ['type' => 'text', 'text' => 'partial'],
                ['type' => 'redacted_thinking', 'data' => 'opaque'],
            ]]))->withProviderOptions(['cacheType' => 'ephemeral', 'cacheTtl' => '1h']),
        ])
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral']])
        ->asText();

    $body = sentBody();
    expect($body['messages'][1]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h'])
        ->and($body)->not->toHaveKey('cache_control');
});

/** Tool output a JSON decoder or a value object would produce. */
class MarkedToolOutputBlock implements \JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['type' => 'text', 'text' => 'serialised', 'cache_control' => ['type' => 'ephemeral']];
    }
}

function sendWithToolOutput(mixed $output): void
{
    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $output)]),
    ])->asText();
}

it('strips a mark from tool output held in objects, and keeps an empty object an object', function (mixed $output, string $expected): void {
    fakeAnthropicOk();

    sendWithToolOutput($output);

    $sent = Http::recorded()[0][0]->body();
    expect(substr_count((string) $sent, 'cache_control'))->toBe(0)
        ->and(json_encode(json_decode((string) $sent)->messages[2]->content[0]->content))->toBe($expected);
})->with([
    'decoded objects' => fn (): array => [json_decode('[{"type":"text","text":"r","cache_control":{"type":"ephemeral"},"meta":{}}]'), '[{"type":"text","text":"r","meta":{}}]'],
    'JsonSerializable' => fn (): array => [[new MarkedToolOutputBlock], '[{"type":"text","text":"serialised"}]'],
]);

it('reports nothing for tool output that carries no mark', function (): void {
    fakeAnthropicOk();
    Log::spy();

    sendWithToolOutput([['type' => 'text', 'text' => 'clean']]);

    Log::shouldNotHaveReceived('warning');
});

it('never changes the caller\'s data, even through a PHP reference', function (): void {
    fakeAnthropicOk();
    $inner = ['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']];
    $output = [];
    $output[0] = &$inner;

    sendWithToolOutput($output);

    expect(substr_count((string) Http::recorded()[0][0]->body(), 'cache_control'))->toBe(0)
        ->and($inner['cache_control'])->toBe(['type' => 'ephemeral']);
});

it('refuses tool output that refers to itself, before anything is sent', function (): void {
    fakeAnthropicOk();
    $cyclic = ['type' => 'text', 'text' => 'r'];
    $cyclic['self'] = &$cyclic;
    $object = new \stdClass;
    $object->self = $object;

    foreach ([[$cyclic], [$object]] as $output) {
        try {
            sendWithToolOutput($output);
            $this->fail('expected a refusal');
        } catch (PrismException $e) {
            expect($e->errorCode())->toBe('invalid_tool_output');
        }
    }

    Http::assertNothingSent();
});

it('strips replayed tool output held in objects, on both replay paths', function (string $path): void {
    fakeAnthropicOk();
    // The block is an array, as stored content is; what the server returned
    // inside it was decoded as objects.
    $result = markedServerToolResult(2);
    $result['content'] = json_decode((string) json_encode($result['content']));

    $stored = $path === 'content_blocks'
        ? new AssistantMessage('found it', additionalContent: ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
            $result,
            ['type' => 'text', 'text' => 'found it'],
        ]])
        : new AssistantMessage('found it', additionalContent: [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => $result['content']]],
        ]);

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([new UserMessage('search'), $stored, new UserMessage('next')])->asText();

    expect(substr_count((string) Http::recorded()[0][0]->body(), 'cache_control'))->toBe(0);
})->with(['content_blocks', 'provider_tool_results']);

it('never changes stored replay content, even through a PHP reference', function (): void {
    fakeAnthropicOk();
    $content = markedServerToolResult(1)['content'];
    $held = &$content[0];

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('search'),
        new AssistantMessage('found it', additionalContent: [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => $content]],
        ]),
        new UserMessage('next'),
    ])->asText();

    expect(substr_count((string) Http::recorded()[0][0]->body(), 'cache_control'))->toBe(0)
        ->and($held['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h']);
});

it('strips every kind of server and MCP tool result', function (string $type, string $use): void {
    fakeAnthropicOk();
    $result = ['type' => $type, 'tool_use_id' => 'srvtoolu_1', 'cache_control' => ['type' => 'ephemeral'], 'content' => [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]]];

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('go'),
        new AssistantMessage('', additionalContent: ['content_blocks' => [
            ['type' => $use, 'id' => 'srvtoolu_1', 'name' => 'tool', 'input' => ['q' => 'x']],
            $result,
            ['type' => 'text', 'text' => 'done'],
        ]]),
        new UserMessage('next'),
    ])->asText();

    expect(substr_count((string) Http::recorded()[0][0]->body(), 'cache_control'))->toBe(0);
})->with([
    ['mcp_tool_result', 'mcp_tool_use'],
    ['web_fetch_tool_result', 'server_tool_use'],
    ['code_execution_tool_result', 'server_tool_use'],
    ['bash_code_execution_tool_result', 'server_tool_use'],
    ['text_editor_code_execution_tool_result', 'server_tool_use'],
]);

it('writes a tool call id into the log escaped', function (): void {
    fakeAnthropicOk();
    Log::spy();
    $id = 'call_1"FAKE LOG LINE';

    Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall($id, 'search', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult($id, 'search', ['q' => 'x'], [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]])]),
    ])->asText();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, '"call_1\\"FAKE LOG LINE"'));
});

// An id holding a line break is no id: refused before anything is logged or sent.
it('writes no line break from a tool call id into the log', function (): void {
    fakeAnthropicOk();
    Log::spy();
    $id = "call_1\nFAKE LOG LINE";

    expect(fn () => Prism::text()->using('anthropic', BUDGET_MODEL)->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall($id, 'search', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult($id, 'search', ['q' => 'x'], [['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']]])]),
    ])->asText())->toThrow(PrismException::class);

    Log::shouldNotHaveReceived('warning');
    Http::assertNothingSent();
});

enum ToolOutputBackedProbe: string
{
    case Alpha = 'alpha';
}

enum ToolOutputUnitProbe
{
    case Beta;
}

function sentToolContent(): string
{
    return (string) json_encode(json_decode((string) Http::recorded()[0][0]->body())->messages[2]->content[0]->content);
}

it('sends tool output the way json_encode would, for enums, dates and built-in objects', function (array $output): void {
    fakeAnthropicOk();

    sendWithToolOutput($output);

    expect(sentToolContent())->toBe(json_encode($output));
})->with([
    'backed enum' => fn (): array => [['v' => ToolOutputBackedProbe::Alpha]],
    'date' => fn (): array => [['at' => new DateTimeImmutable('2026-01-02T03:04:05Z')]],
    'ArrayObject' => fn (): array => [['bag' => new ArrayObject(['a' => 2])]],
    'empty ArrayObject' => fn (): array => [['bag' => new ArrayObject]],
    'float with zero fraction in a built-in object' => fn (): array => [['bag' => new ArrayObject(['f' => 1.0])]],
]);

it('still strips a mark held inside a built-in object', function (): void {
    fakeAnthropicOk();

    sendWithToolOutput([new ArrayObject(['type' => 'text', 'text' => 'r', 'cache_control' => ['type' => 'ephemeral']])]);

    expect(sentToolContent())->toBe('[{"type":"text","text":"r"}]');
});

it('refuses tool output JSON cannot send, before anything is sent', function (array $output): void {
    fakeAnthropicOk();

    expect(fn (): mixed => sendWithToolOutput($output))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });

    Http::assertNothingSent();
})->with([
    'enum with no value' => fn (): array => [['u' => ToolOutputUnitProbe::Beta]],
    'built-in object JSON cannot encode' => fn (): array => [['bag' => new ArrayObject(['bad' => NAN])]],
]);

it('keeps a JSON object an object when removing a mark leaves it empty or list-shaped', function (): void {
    fakeAnthropicOk();

    sendWithToolOutput([['cache_control' => ['type' => 'ephemeral']], [0 => 'a', 'cache_control' => ['type' => 'ephemeral']], ['x', 'y']]);

    expect(sentToolContent())->toBe('[{},{"0":"a"},["x","y"]]');
});

function toolOutputNestedTo(int $levels): array
{
    $value = 'leaf';
    for ($i = 1; $i < $levels; $i++) {
        $value = ['n' => $value];
    }

    return [$value];
}

it('sends tool output nested just under the cap', function (): void {
    fakeAnthropicOk();

    sendWithToolOutput(toolOutputNestedTo(479));

    Http::assertSentCount(1);
});

it('refuses tool output nested past the cap with the coded error, never a bare encoding failure', function (int $levels): void {
    fakeAnthropicOk();

    expect(fn (): mixed => sendWithToolOutput(toolOutputNestedTo($levels)))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('invalid_tool_output');
        });

    Http::assertNothingSent();
})->with([481, 505, 511, 600]);

it('reports a stored turn\'s replayed server tool marks once, however many steps replay it', function (string $path): void {
    fakeAnthropicOk();
    $lines = 0;
    Log::listen(function (MessageLogged $logged) use (&$lines): void {
        $lines += str_contains($logged->message, 'tool_output cache breakpoint(s) from "web_search_tool_result" "srvtoolu_1"') ? 1 : 0;
    });
    $call = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    $result = markedServerToolResult(3);
    $stored = $path === 'content_blocks'
        ? new AssistantMessage('found it', additionalContent: ['content_blocks' => [$call, $result, ['type' => 'text', 'text' => 'found it']]])
        : new AssistantMessage('found it', additionalContent: [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"x"}']],
            'provider_tool_results' => [$result],
        ]);

    foreach ([1, 2, 3] as $step) {
        Prism::text()->using('anthropic', BUDGET_MODEL)
            ->withMessages([new UserMessage('q'), $stored, new UserMessage("step {$step}")])
            ->asText();
    }

    Http::assertSentCount(3);
    expect($lines)->toBe(1);
})->with(['content_blocks', 'provider_tool_results']);

it('reports a stored turn\'s replayed server tool marks once when the turn is rebuilt for a malformed answered call', function (): void {
    fakeAnthropicOk();
    $lines = 0;
    Log::listen(function (MessageLogged $logged) use (&$lines): void {
        $lines += str_contains($logged->message, 'tool_output cache breakpoint(s) from "web_search_tool_result" "srvtoolu_1"') ? 1 : 0;
    });
    $call = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    // The answered call's arguments are not JSON, so every read of the
    // conversation rebuilds this turn without them: a new object each step.
    // Its stored tool_use block is the provider's own record of the call
    // (same id, name and raw text), so it holds the call.
    $stored = new AssistantMessage(
        'found it',
        [new ToolCall('toolu_9', 'lookup', '{not json')],
        additionalContent: ['content_blocks' => [
            $call,
            markedServerToolResult(2),
            ['type' => 'text', 'text' => 'found it'],
            ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'lookup', 'input' => '{not json'],
        ]],
    );
    $answer = new ToolResultMessage([new ToolResult('toolu_9', 'lookup', [], 'ok')]);

    foreach ([1, 2, 3] as $step) {
        Prism::text()->using('anthropic', BUDGET_MODEL)
            ->withMessages([new UserMessage('q'), $stored, $answer, new UserMessage("step {$step}")])
            ->asText();
    }

    Http::assertSentCount(3);
    expect($lines)->toBe(1);
});

/** An automatic mark given as $container, one container type per case. */
function automaticMarkAs(string $container, ?string $ttl = null): mixed
{
    $control = array_filter(['type' => 'ephemeral', 'ttl' => $ttl]);

    return match ($container) {
        'stdClass' => (object) $control,
        'ArrayObject' => new ArrayObject($control),
        'JsonSerializable' => new class($control) implements \JsonSerializable
        {
            /** @param array<string, string> $control */
            public function __construct(protected array $control) {}

            /** @return array<string, string> */
            public function jsonSerialize(): array
            {
                return $this->control;
            }
        },
    };
}

/** Sends four explicit marks plus an automatic mark given as $container, in $mode. */
function sendWithObjectAutomaticMark(string $mode, mixed $control, bool $fourExplicit = true): void
{
    $mode === 'stream' ? fakeAnthropicStream() : fakeAnthropicOk();
    $messages = $fourExplicit
        ? [explicit('a'), new AssistantMessage('1'), explicit('b'), new AssistantMessage('2'), explicit('c'), new AssistantMessage('3'), explicit('d')]
        : [new UserMessage('a')];
    $system = $fourExplicit ? [] : [(new SystemMessage('core'))->withProviderOptions(['cacheType' => 'ephemeral'])];

    if ($mode === 'structured') {
        Prism::structured()->using('anthropic', BUDGET_MODEL)
            ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']))
            ->withSystemPrompts($system)->withMessages($messages)
            ->withProviderOptions(['cache_control' => $control])->asStructured();

        return;
    }

    $pending = Prism::text()->using('anthropic', BUDGET_MODEL)->withSystemPrompts($system)->withMessages($messages)
        ->withProviderOptions(['cache_control' => $control]);

    if ($mode === 'stream') {
        foreach ($pending->asStream() as $ignored) {
            // Drain.
        }

        return;
    }

    $pending->asText();
}

it('counts an automatic mark of any container type toward the four, and gives it up first', function (string $mode, string $container): void {
    sendWithObjectAutomaticMark($mode, automaticMarkAs($container));

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    expect($body)->not->toHaveKey('cache_control')
        ->and(array_column(wireMarks($body), 0))->toBe([
            'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0', 'messages.6.content.0',
        ]);
})->with(['text', 'structured', 'stream'])->with(['stdClass', 'ArrayObject', 'JsonSerializable']);

it('reads the TTL of an automatic mark of any container type', function (string $mode, string $container): void {
    sendWithObjectAutomaticMark($mode, automaticMarkAs($container, '1h'), fourExplicit: false);

    $body = sentBody();
    expectAcceptableToAnthropic($body);
    // A 1h automatic mark may not follow the explicit 5m system mark: given up.
    expect($body)->not->toHaveKey('cache_control');
})->with(['text', 'structured', 'stream'])->with(['stdClass', 'ArrayObject', 'JsonSerializable']);

it('keeps an automatic mark of any container type that breaks no rule, as sent', function (string $container): void {
    sendWithObjectAutomaticMark('text', automaticMarkAs($container), fourExplicit: false);

    expect(json_decode((string) Http::recorded()[0][0]->body(), true)['cache_control'] ?? null)->toBe(['type' => 'ephemeral']);
})->with(['stdClass', 'ArrayObject', 'JsonSerializable']);

it('counts an automatic mark of any container type next to three tool marks', function (string $container, ?string $toolTtl): void {
    fakeAnthropicOk();

    $tools = array_map(
        fn (string $name): Tool => (new Tool)->as($name)->for('Search')->withStringParameter('q', 'Query')->using(fn (): string => 'r')
            ->withProviderOptions(array_filter(['cacheType' => 'ephemeral', 'cacheTtl' => $toolTtl])),
        ['one', 'two', 'three'],
    );
    $control = $container === 'array' ? ['type' => 'ephemeral', 'ttl' => '1h'] : automaticMarkAs($container, '1h');

    Prism::text()->using('anthropic', BUDGET_MODEL)
        ->withTools($tools)
        ->withMessages([new UserMessage('a')])
        ->withProviderOptions(['cache_control' => $control])
        ->asText();

    $wire = json_decode((string) Http::recorded()[0][0]->body(), true);
    expectAcceptableToAnthropic($wire);
    expect(count(wireMarks($wire)))->toBeLessThanOrEqual(4);

    if ($toolTtl === '1h') {
        expect(wireMarks($wire))->toBe([['tools.0', '1h'], ['tools.1', '1h'], ['tools.2', '1h'], ['cache_control', '1h']])
            ->and($wire['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h']);
    } else {
        // A 1h automatic mark may not follow the 5m tool marks: given up.
        expect(wireMarks($wire))->toBe([['tools.0', '5m'], ['tools.1', '5m'], ['tools.2', '5m']])
            ->and($wire)->not->toHaveKey('cache_control');
    }
})->with(['array', 'stdClass', 'ArrayObject', 'JsonSerializable'])->with(['5m' => [null], '1h' => ['1h']]);

it('keeps four marks when three tool marks, a message mark and an automatic mark object compete', function (string $container): void {
    fakeAnthropicOk();

    $tools = array_map(
        fn (string $name): Tool => (new Tool)->as($name)->for('Search')->withStringParameter('q', 'Query')->using(fn (): string => 'r')
            ->withProviderOptions(['cacheType' => 'ephemeral']),
        ['one', 'two', 'three'],
    );
    $control = $container === 'array' ? ['type' => 'ephemeral', 'ttl' => '1h'] : automaticMarkAs($container, '1h');

    Prism::text()->using('anthropic', BUDGET_MODEL)
        ->withTools($tools)
        ->withMessages([explicit('a')])
        ->withProviderOptions(['cache_control' => $control])
        ->asText();

    $wire = json_decode((string) Http::recorded()[0][0]->body(), true);
    expectAcceptableToAnthropic($wire);
    expect(wireMarks($wire))->toBe([['tools.0', '5m'], ['tools.1', '5m'], ['tools.2', '5m'], ['messages.0.content.0', '5m']])
        ->and($wire)->not->toHaveKey('cache_control');
})->with(['array', 'stdClass', 'ArrayObject', 'JsonSerializable']);
