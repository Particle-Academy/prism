<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;

/*
 * A completed Responses reply that holds a call and gives a reason why it
 * stopped ends like an incomplete reply with that reason: no call runs. The
 * token limit is the exception, see CutOffLastCallTest. A whole xAI reply runs
 * its calls without a finish reason, but not with one that nobody knows.
 */

/** Stands for a reply without the field. */
const REASON_BESIDE_LEFT_OUT = '~left out~';

/** @return array<string, mixed> */
function reasonBesideCall(): array
{
    return ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'status' => 'completed', 'name' => 'pay', 'arguments' => '{"to":"Bob"}'];
}

/** @return array<string, mixed> */
function reasonBesideMessage(string $type = 'output_text'): array
{
    $part = $type === 'refusal' ? ['type' => 'refusal', 'refusal' => 'I cannot help.'] : ['type' => 'output_text', 'text' => '{"a":"x"}', 'annotations' => []];

    return ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [$part]];
}

/**
 * @param  list<array<string, mixed>>  $output
 * @return array<string, mixed>
 */
function reasonBesideReply(array $output, string $status, mixed $details): array
{
    return array_filter([
        'id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-5', 'status' => $status, 'incomplete_details' => $details,
        'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ], fn (mixed $value): bool => $value !== REASON_BESIDE_LEFT_OUT);
}

/**
 * The reply as a stream.
 *
 * @param  array<string, mixed>  $reply
 * @param  bool  $streamed  whether the call has events of its own
 */
function reasonBesideStream(array $reply, bool $streamed): string
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-5', 'status' => 'in_progress', 'output' => []]],
        ...($streamed ? [
            ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => [...reasonBesideCall(), 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => reasonBesideCall()],
        ] : []),
        ['type' => ($reply['status'] ?? null) === 'incomplete' ? 'response.incomplete' : 'response.completed', 'response' => $reply],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

/**
 * Asks once, with a tool that counts its calls.
 *
 * @param  'text'|'structured'|'stream'  $way
 * @return array{error: ?string, says: ?string, end: ?FinishReason, ran: list<string>, asked: int, told: int, kept: int, sent: int}
 */
function reasonBesideSend(string $provider, string $way, string $body, bool $gated = false): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'responses');
    $got = ['error' => null, 'says' => null, 'end' => null, 'ran' => [], 'asked' => 0, 'told' => 0, 'kept' => 0, 'sent' => 0];
    Http::swap(new Factory);
    Http::fake(function () use (&$got, $body, $way) {
        $got['sent']++;

        return Http::response($body, 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$got): string {
        $got['ran'][] = $to;

        return 'PAID';
    })->requiresApproval($gated);
    $calls = fn (array $items): int => count(array_filter($items, fn (array $item): bool => $item['type'] === 'function_call'));

    try {
        if ($way === 'stream') {
            foreach (Prism::text()->using($provider, 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStream() as $event) {
                $got['told'] += (int) ($event instanceof ToolCallEvent);
                $got['asked'] += (int) ($event instanceof ToolApprovalRequestEvent);
                $got['kept'] += $event instanceof StepFinishEvent ? $calls($event->additionalContent['output_items'] ?? []) : 0;
                $got['end'] = $event instanceof StreamEndEvent ? $event->finishReason : $got['end'];
            }
        } else {
            $response = $way === 'structured'
                ? Prism::structured()->using($provider, 'gpt-5')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asStructured()
                : Prism::text()->using($provider, 'gpt-5')->withTools([$tool])->withMaxSteps(1)->withPrompt('GO')->asText();
            $step = $response->steps[0];
            $got['end'] = $response->finishReason;
            $got['told'] = count($step->toolCalls);
            $got['asked'] = count($step->toolApprovalRequests);
            $got['kept'] = $calls($step->additionalContent['output_items'] ?? []);
        }
    } catch (Throwable $error) {
        $got['error'] = $error::class;
        $got['says'] = $error->getMessage();
    }

    return $got;
}

/** @param  list<array<string, mixed>>  $output */
function reasonBesideAsk(string $way, array $output, string $status, mixed $details, bool $gated = false, bool $streamed = true): array
{
    $reply = reasonBesideReply($output, $status, $details);

    return reasonBesideSend('openai', $way, $way === 'stream' ? reasonBesideStream($reply, $streamed) : (string) json_encode($reply), $gated);
}

dataset('reason beside ways', ['text', 'structured', 'stream']);
dataset('reason beside statuses', ['completed' => ['completed'], 'no status' => [REASON_BESIDE_LEFT_OUT]]);
dataset('reason beside tools', ['needs no approval' => [false], 'needs approval' => [true]]);

it('runs no call of a completed reply that gives another reason than the token limit', function (string $way, string $status, bool $gated, mixed $reason, ?FinishReason $whole, ?FinishReason $streamed, string $says): void {
    $output = [reasonBesideMessage(), reasonBesideCall()];
    $got = reasonBesideAsk($way, $output, $status, ['reason' => $reason], $gated);
    $end = $way === 'stream' ? $streamed : $whole;
    $error = $way === 'stream' ? PrismStreamDecodeException::class : PrismException::class;

    expect([$got['ran'], $got['asked'], $got['kept'], $got['sent']])->toBe([[], 0, 0, 1])
        ->and([$got['error'], $got['end']])->toBe($end instanceof FinishReason ? [null, $end] : [$error, null])
        ->and((string) $got['says'])->toContain($end instanceof FinishReason ? '' : $says)
        // Nothing the app sees differs from an incomplete reply with this reason.
        ->and($got)->toBe(reasonBesideAsk($way, $output, 'incomplete', ['reason' => $reason], $gated));
})->with('reason beside ways')->with('reason beside statuses')->with('reason beside tools')->with([
    'filtered' => ['content_filter', FinishReason::ContentFilter, FinishReason::ContentFilter, ''],
    'steered' => ['steered', null, null, 'was steered to another request'],
    'too many messages' => ['max_messages', FinishReason::Length, FinishReason::Length, ''],
    'a new word' => ['a_new_reason', null, FinishReason::Length, 'max tokens exceeded'],
    'an empty text' => ['', null, FinishReason::Length, 'max tokens exceeded'],
    'zero' => [0, null, FinishReason::Length, 'max tokens exceeded'],
    'false' => [false, null, FinishReason::Length, 'max tokens exceeded'],
    'an empty list' => [[], null, FinishReason::Length, 'max tokens exceeded'],
    'a list' => [['content_filter'], null, FinishReason::Length, 'max tokens exceeded'],
]);

it('runs no call of such a stream that stands only in the events or only in the list', function (bool $streamed, array $output): void {
    $got = reasonBesideAsk('stream', $output, 'completed', ['reason' => 'content_filter'], streamed: $streamed);

    expect([$got['error'], $got['ran'], $got['end'], $got['kept'], $got['told']])->toBe([null, [], FinishReason::ContentFilter, 0, (int) $streamed]);
})->with([
    'only in the events' => [true, fn (): array => [reasonBesideMessage()]],
    'only in the list' => [false, fn (): array => [reasonBesideMessage(), reasonBesideCall()]],
]);

it('gives the reason of such a reply also when the model declined', function (string $way): void {
    $got = reasonBesideAsk($way, [reasonBesideMessage('refusal'), reasonBesideCall()], 'completed', ['reason' => 'content_filter']);

    expect([$got['ran'], $got['kept'], $got['sent']])->toBe([[], 0, 1])
        ->and($got)->toBe(reasonBesideAsk($way, [reasonBesideMessage('refusal'), reasonBesideCall()], 'incomplete', ['reason' => 'content_filter']));
})->with('reason beside ways');

it('runs the call of a completed reply that gives no reason or the token limit', function (string $way, string $status, mixed $details): void {
    $got = reasonBesideAsk($way, [reasonBesideMessage(), reasonBesideCall()], $status, $details);

    expect([$got['error'], $got['ran'], $got['end'], $got['sent']])->toBe([null, ['Bob'], FinishReason::ToolCalls, 1]);
})->with('reason beside ways')->with('reason beside statuses')->with([
    'no details' => [REASON_BESIDE_LEFT_OUT],
    'details of null' => [null],
    'a reason of null' => [['reason' => null]],
    'the token limit' => [['reason' => 'max_output_tokens']],
]);

it('ends a completed reply without a call as before, whatever reason it gives', function (string $way, mixed $reason): void {
    $got = reasonBesideAsk($way, [reasonBesideMessage()], 'completed', ['reason' => $reason], streamed: false);

    expect([$got['error'], $got['end'], $got['sent']])->toBe([null, FinishReason::Stop, 1]);
})->with('reason beside ways')->with(['content_filter', 'steered', 'a_new_reason']);

/** A whole or streamed xAI reply; `$call` puts a finished call beside its text. */
function reasonBesideXai(string $way, mixed $reason, bool $call): string
{
    $calls = $call ? ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]] : [];
    $reply = fn (string $key, array $message, mixed $finish): string => (string) json_encode([
        'id' => 'c', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        'choices' => [['index' => 0, $key => ['role' => 'assistant', 'content' => 'x', ...$message], ...($finish === REASON_BESIDE_LEFT_OUT ? [] : ['finish_reason' => $finish])]],
    ]);

    return $way === 'stream'
        ? 'data: '.$reply('delta', $calls, null)."\n\ndata: ".$reply('delta', [], $reason)."\n\ndata: [DONE]\n\n"
        : $reply('message', $calls, $reason);
}

dataset('reason beside reasons that are no text', [
    'zero' => [0], 'zero as a text' => ['0'], 'false' => [false], 'an empty list' => [[]],
    'a number' => [7], 'true' => [true], 'a list' => [['stop']],
]);

it('runs no call of a whole xAI reply whose finish reason nobody knows', function (mixed $reason, bool $gated): void {
    $got = reasonBesideSend('xai', 'text', reasonBesideXai('text', $reason, true), $gated);

    expect([$got['error'], $got['ran'], $got['asked'], $got['sent']])->toBe([PrismException::class, [], 0, 1])
        ->and($got['says'])->toBe('XAI: the reply holds a function call but ended for an unknown reason, so none of its calls ran.');
})->with('reason beside reasons that are no text')->with('reason beside tools');

it('runs no call of a streamed xAI reply with such a finish reason', function (mixed $reason): void {
    expect(reasonBesideSend('xai', 'stream', reasonBesideXai('stream', $reason, true))['ran'])->toBe([]);
})->with('reason beside reasons that are no text');

it('takes a whole xAI reply without a call that ends with such a finish reason', function (mixed $reason): void {
    $got = reasonBesideSend('xai', 'text', reasonBesideXai('text', $reason, false));

    expect([$got['error'], $got['end'], $got['sent']])->toBe([null, FinishReason::Unknown, 1]);
})->with('reason beside reasons that are no text');

it('runs the call of a whole xAI reply that ends with tool_calls or gives no finish reason', function (mixed $reason): void {
    $got = reasonBesideSend('xai', 'text', reasonBesideXai('text', $reason, true));

    expect([$got['error'], $got['ran'], $got['end'], $got['sent']])->toBe([null, ['Bob'], FinishReason::ToolCalls, 1]);
})->with(['tool_calls' => ['tool_calls'], 'left out' => [REASON_BESIDE_LEFT_OUT], 'null' => [null], 'empty' => ['']]);
