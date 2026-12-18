<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolDispatch;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| G-455: one check before every tool dispatch
|--------------------------------------------------------------------------
|
| Every test enters where a real caller does -- Prism::text(), structured(),
| asStream() -- with a faked provider that asks for tool calls, and a tool
| whose handler records that it ran. The oracle is only what ran and what was
| sent back to the provider; it never asks the hook what it decided.
|
*/

/** @param  list<array{id: string, name: string, input: array<string, mixed>}>  $calls */
function anthropicToolUse(array $calls): array
{
    return [
        'id' => 'msg_tool',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => array_map(fn (array $call): array => ['type' => 'tool_use', ...$call], $calls),
        'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ];
}

function anthropicDone(string $text = '{"value":"done"}'): array
{
    return [
        'id' => 'msg_done',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ];
}

/** @param  list<array<string, mixed>>  $responses */
function fakeAnthropicSequence(array $responses): void
{
    Http::preventStrayRequests();
    $sequence = Http::sequence();
    foreach ($responses as $response) {
        $sequence->push($response);
    }
    Http::fake(['api.anthropic.com/*' => $sequence]);
}

function recordingTool(string $name, array &$ran, bool $concurrent = false): Tool
{
    $tool = (new Tool)->as($name)->for("The {$name} tool")->withStringParameter('q', 'Query')
        ->using(function (string $q) use (&$ran, $name): string {
            $ran[] = "{$name}:{$q}";

            return "{$name} result";
        });

    return $concurrent ? $tool->concurrent() : $tool;
}

/** The tool_result blocks the second request sent back, by tool_use_id. */
function sentToolResults(): array
{
    $recorded = Http::recorded();
    $results = [];

    foreach ($recorded as [$request]) {
        foreach ($request->data()['messages'] ?? [] as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $results[$block['tool_use_id']] = $block['content'];
                }
            }
        }
    }

    return $results;
}

it('changes nothing when no hook is set', function (): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)->asText();

    expect($ran)->toBe(['search:a'])
        ->and(sentToolResults())->toBe(['t1' => 'search result']);
});

it('shows the hook the exact call and runs it when the hook returns null', function (): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];
    $seen = [];
    $tool = recordingTool('search', $ran);

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')->withTools([$tool])->withMaxSteps(3)
        ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen, &$ran): ?string {
            $seen[] = [$dispatch->toolCallId, $dispatch->toolName, $dispatch->arguments, $dispatch->concurrent, $dispatch->approvalId, $ran];

            return null;
        })
        ->asText();

    // The hook ran BEFORE the tool: the tool had not run when it was asked.
    expect($seen)->toBe([['t1', 'search', ['q' => 'a'], false, null, []]])
        ->and($ran)->toBe(['search:a']);
});

it('does not dispatch a vetoed call and answers it with the veto', function (string $mode): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];
    $veto = fn (ToolDispatch $dispatch): string => 'refused by policy';

    if ($mode === 'structured') {
        Prism::structured()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
            ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']))
            ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)->beforeToolDispatch($veto)->asStructured();
    } else {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
            ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)->beforeToolDispatch($veto)->asText();
    }

    expect($ran)->toBe([])
        ->and(sentToolResults())->toBe(['t1' => 'refused by policy']);
})->with(['text', 'structured']);

it('does not dispatch a vetoed call on a stream', function (): void {
    $toolUse = [
        ['type' => 'message_start', 'message' => ['id' => 'm1', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 't1', 'name' => 'search', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"a"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 2]],
        ['type' => 'message_stop'],
    ];
    $done = [
        ['type' => 'message_start', 'message' => ['id' => 'm2', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'ok']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]],
        ['type' => 'message_stop'],
    ];
    $sse = fn (array $events): string => implode('', array_map(fn (array $e): string => 'event: '.$e['type']."\ndata: ".json_encode($e)."\n\n", $events));

    Http::preventStrayRequests();
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push($sse($toolUse), 200, ['Content-Type' => 'text/event-stream'])
        ->push($sse($done), 200, ['Content-Type' => 'text/event-stream'])]);
    $ran = [];
    $results = [];

    foreach (Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(fn (ToolDispatch $dispatch): string => 'refused')
        ->asStream() as $event) {
        if ($event instanceof ToolResultEvent) {
            $results[] = [$event->toolResult->toolCallId, $event->success, $event->error];
        }
    }

    expect($ran)->toBe([])
        ->and(sentToolResults())->toBe(['t1' => 'refused'])
        ->and($results)->toBe([['t1', false, 'refused']]);
});

it('reports a vetoed call to telemetry as failed, of kind vetoed', function (): void {
    config()->set('prism.telemetry.enabled', true);
    Event::fake([ToolInvoked::class]);
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(fn (): string => 'refused by policy')->asText();

    expect($ran)->toBe([]);
    Event::assertDispatched(ToolInvoked::class, fn (ToolInvoked $event): bool => $event->toolCallId === 't1'
        && $event->failed
        && $event->failure === 'vetoed');
});

it('never answers a blank refusal with an empty result', function (string $blank): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(fn (): string => $blank)->asText();

    expect($ran)->toBe([])
        ->and(sentToolResults())->toBe(['t1' => 'The tool call was refused.']);
})->with(['empty' => '', 'whitespace' => "  \n"]);

it('dispatches nothing and sends nothing more when the hook throws', function (): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    expect(fn () => Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(fn (ToolDispatch $dispatch) => throw new RuntimeException('journal unavailable'))
        ->asText())->toThrow(RuntimeException::class, 'journal unavailable');

    expect($ran)->toBe([]);
    Http::assertSentCount(1);
});

it('refuses a hook that returns anything but null or a string', function (mixed $verdict): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    expect(fn () => Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(fn (ToolDispatch $dispatch): mixed => $verdict)
        ->asText())->toThrow(PrismException::class, 'must return null');

    expect($ran)->toBe([]);
})->with(['false' => false, 'true' => true, 'zero' => 0, 'array' => [[]]]);

it('writes the model-supplied call id into the bad-return error as an escaped string', function (): void {
    $id = 't1"Injected: line'.chr(92);
    fakeAnthropicSequence([anthropicToolUse([['id' => $id, 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];

    try {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
            ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
            ->beforeToolDispatch(fn (ToolDispatch $dispatch): mixed => false)
            ->asText();
        $message = null;
    } catch (PrismException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toEndWith('for tool call "t1'.chr(92).'"Injected: line'.chr(92).chr(92).'".')
        ->and($ran)->toBe([]);
});

// A call id holding control characters is no id: refused before the hook or
// any tool runs, so it never reaches an error message.
it('refuses a model-supplied call id holding control characters before the hook runs', function (): void {
    $id = 't1'.chr(10).'Injected: line'.chr(27).'[2J';
    fakeAnthropicSequence([anthropicToolUse([['id' => $id, 'name' => 'search', 'input' => ['q' => 'a']]]), anthropicDone()]);
    $ran = [];
    $hooked = 0;
    $code = null;

    try {
        Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
            ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
            ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$hooked): mixed {
                $hooked++;

                return false;
            })
            ->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    expect($code)->toBe('invalid_tool_call_id')
        ->and($hooked)->toBe(0)
        ->and($ran)->toBe([]);
});

it('puts every concurrent call to the hook before any of them runs', function (): void {
    config()->set('concurrency.default', 'sync');
    fakeAnthropicSequence([anthropicToolUse([
        ['id' => 't1', 'name' => 'alpha', 'input' => ['q' => 'a']],
        ['id' => 't2', 'name' => 'beta', 'input' => ['q' => 'b']],
        ['id' => 't3', 'name' => 'gamma', 'input' => ['q' => 'c']],
    ]), anthropicDone()]);
    $ran = [];
    $order = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('alpha', $ran, true), recordingTool('beta', $ran, true), recordingTool('gamma', $ran)])
        ->withMaxSteps(3)
        ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$order, &$ran): ?string {
            $order[] = [$dispatch->toolCallId, $dispatch->concurrent, count($ran)];

            return $dispatch->toolName === 'beta' ? 'beta refused' : null;
        })
        ->asText();

    // Both concurrent calls were asked before either ran; the sequential one
    // was asked after the group finished.
    expect($order)->toBe([['t1', true, 0], ['t2', true, 0], ['t3', false, 1]])
        ->and($ran)->toBe(['alpha:a', 'gamma:c'])
        ->and(sentToolResults())->toBe(['t1' => 'alpha result', 't2' => 'beta refused', 't3' => 'gamma result']);
});

it('runs nothing in a concurrent group when the hook throws on any call of it', function (): void {
    config()->set('concurrency.default', 'sync');
    fakeAnthropicSequence([anthropicToolUse([
        ['id' => 't1', 'name' => 'alpha', 'input' => ['q' => 'a']],
        ['id' => 't2', 'name' => 'beta', 'input' => ['q' => 'b']],
    ]), anthropicDone()]);
    $ran = [];

    expect(fn () => Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('alpha', $ran, true), recordingTool('beta', $ran, true)])
        ->withMaxSteps(3)
        ->beforeToolDispatch(fn (ToolDispatch $dispatch): ?string => $dispatch->toolName === 'beta' ? throw new RuntimeException('stop') : null)
        ->asText())->toThrow(RuntimeException::class, 'stop');

    expect($ran)->toBe([]);
    Http::assertSentCount(1);
});

it('puts an approved call to the hook on resume, with its approval id', function (?string $verdict, array $expectedRan): void {
    fakeAnthropicSequence([anthropicDone()]);
    $ran = [];
    $seen = [];
    $tool = recordingTool('search', $ran)->requiresApproval();

    Prism::text()->using('anthropic', 'claude-opus-5-5')
        ->withMessages([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('t1', 'search', ['q' => 'a'])], [], [new ToolApprovalRequest('apr_1', 't1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
            new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        ])
        ->withTools([$tool])->withMaxSteps(3)
        ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen, $verdict): ?string {
            $seen[] = [$dispatch->toolCallId, $dispatch->approvalId];

            return $verdict;
        })
        ->asText();

    expect($seen)->toBe([['t1', 'apr_1']])
        ->and($ran)->toBe($expectedRan);
})->with([
    'allowed' => [null, ['search:a']],
    'vetoed' => ['not now', []],
]);

it('is not asked about a call core does not dispatch', function (): void {
    fakeAnthropicSequence([anthropicToolUse([
        ['id' => 't1', 'name' => 'missing_tool', 'input' => ['q' => 'a']],
        ['id' => 't2', 'name' => 'gated', 'input' => ['q' => 'b']],
    ]), anthropicDone()]);
    $ran = [];
    $seen = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('gated', $ran)->requiresApproval()])->withMaxSteps(3)
        ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen): ?string {
            $seen[] = $dispatch->toolCallId;

            return null;
        })
        ->asText();

    expect($seen)->toBe([])
        ->and($ran)->toBe([]);
});

it('reports a vetoed concurrent call to telemetry as failed, of kind vetoed', function (): void {
    config()->set('concurrency.default', 'sync');
    config()->set('prism.telemetry.enabled', true);
    Event::fake([ToolInvoked::class]);
    fakeAnthropicSequence([anthropicToolUse([
        ['id' => 't1', 'name' => 'alpha', 'input' => ['q' => 'a']],
        ['id' => 't2', 'name' => 'beta', 'input' => ['q' => 'b']],
    ]), anthropicDone()]);
    $ran = [];

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('alpha', $ran, true), recordingTool('beta', $ran, true)])
        ->withMaxSteps(3)
        ->beforeToolDispatch(fn (ToolDispatch $dispatch): ?string => $dispatch->toolName === 'beta' ? 'beta refused' : null)
        ->asText();

    expect($ran)->toBe(['alpha:a']);
    Event::assertDispatched(ToolInvoked::class, fn (ToolInvoked $event): bool => $event->toolCallId === 't2'
        && $event->failed
        && $event->failure === 'vetoed');
});

it('does not put a call with unreadable arguments to the hook, and does not run it', function (): void {
    fakeAnthropicSequence([anthropicToolUse([['id' => 't1', 'name' => 'search', 'input' => '{"q": "a"']]), anthropicDone()]);
    $ran = [];
    $asked = 0;

    Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
        ->withTools([recordingTool('search', $ran)])->withMaxSteps(3)
        ->beforeToolDispatch(function () use (&$asked): ?string {
            $asked++;

            return null;
        })->asText();

    expect($asked)->toBe(0)
        ->and($ran)->toBe([]);
});
