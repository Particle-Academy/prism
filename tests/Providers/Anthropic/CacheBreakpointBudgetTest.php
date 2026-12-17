<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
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

it('counts a mark nested in a tool result, and sends tool output byte for byte', function (): void {
    fakeAnthropicOk();

    // Tool output that imitates an internal tag. It is the tool's data: it is
    // sent exactly as returned and counted as a mark the caller placed, so the
    // derived mark is the one that gives way.
    $toolOutput = [[
        'type' => 'text',
        'text' => 'result',
        'cache_control' => ['type' => 'ephemeral', 'prism_derived_mark' => true],
    ]];

    Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'),
            (new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]))->withCacheHint(CacheStability::Stable),
            (new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $toolOutput)]))->withCacheHint(CacheStability::Volatile),
        ])
        ->asText();

    $body = sentBody();
    expectAcceptableToAnthropic(array_replace($body, ['messages' => array_slice($body['messages'], 0, 6)]));
    expect(array_column(wireMarks($body), 0))->toBe([
        'messages.0.content.0', 'messages.2.content.0', 'messages.4.content.0',
    ])
        ->and(json_encode($body['messages'][6]['content'][0]['content']))->toBe(json_encode($toolOutput));
});

it('refuses a request whose tool output pushes explicit marks over four', function (): void {
    fakeAnthropicOk();

    $toolOutput = [['type' => 'text', 'text' => 'result', 'cache_control' => ['type' => 'ephemeral']]];

    expect(fn () => Prism::text()
        ->using('anthropic', BUDGET_MODEL)
        ->withMessages([
            explicit('a'), new AssistantMessage('1'),
            explicit('b'), new AssistantMessage('2'),
            explicit('c'), new AssistantMessage('3'),
            explicit('d'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'])]),
            new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $toolOutput)]),
        ])
        ->asText())->toThrow(PrismException::class, 'at most 4');

    Http::assertNothingSent();
});
