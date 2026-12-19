<?php

declare(strict_types=1);

namespace Tests\Regression;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;

/*
 * A streamed OpenAI Responses call arrives in parts: argument deltas, an
 * arguments done event and a finished output item. When the parts disagree
 * on what the call is, no tool runs and nothing more is sent.
 */

/**
 * @param  array<string, mixed>  $doneItem  what replaces the finished item's fields
 */
function responsesPartsStream(string $deltas, ?string $argumentsDone, array $doneItem): string
{
    $item = ['id' => 'fc_1', 'type' => 'function_call', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => $deltas, 'status' => 'completed'];
    $done = array_filter([...$item, ...$doneItem], fn (mixed $value): bool => $value !== null);
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'r1', 'model' => 'm']],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '']],
        ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => $deltas],
        ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => $argumentsDone ?? $deltas],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $done],
        ['type' => 'response.completed', 'response' => ['id' => 'r1', 'model' => 'm', 'status' => 'completed', 'output' => [$done], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

function responsesPartsText(): string
{
    $events = [
        ['type' => 'response.created', 'response' => ['id' => 'r2', 'model' => 'm']],
        ['type' => 'response.output_text.delta', 'output_index' => 0, 'item_id' => 'msg_1', 'delta' => 'done'],
        ['type' => 'response.completed', 'response' => ['id' => 'r2', 'model' => 'm', 'status' => 'completed', 'output' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
    ];

    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

/**
 * @param  array<string, mixed>  $doneItem
 * @return array{0: int, 1: ?string, 2: int}
 */
function responsesPartsRun(string $deltas, ?string $argumentsDone, array $doneItem): array
{
    config()->set('prism.providers.openai.api_key', 'fake-key');
    config()->set('prism.providers.openai.api_format', 'responses');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::sequence()
        ->push(responsesPartsStream($deltas, $argumentsDone, $doneItem), 200, ['Content-Type' => 'text/event-stream'])
        ->push(responsesPartsText(), 200, ['Content-Type' => 'text/event-stream'])]);

    $runs = 0;
    $tool = (new Tool)->as('pay')->for('pay')->withNumberParameter('amount', 'amount', false)->using(function (int|float $amount = 0) use (&$runs): string {
        $runs++;

        return 'paid';
    });

    $code = null;

    try {
        iterator_to_array(Prism::text()->using('openai', 'm')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asStream(), false);
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return [$runs, $code, Http::recorded()->count()];
}

it('runs a streamed call whose parts agree', function (): void {
    expect(responsesPartsRun('{"amount":1}', null, []))->toBe([1, null, 2]);
});

it('runs no tool for a streamed call whose finished item carries other arguments than its deltas', function (string $done): void {
    expect(responsesPartsRun('{"amount":1}', null, ['arguments' => $done]))->toBe([0, 'malformed_tool_call_arguments', 1]);
})->with(['another value' => '{"amount":1000000}', 'a key written twice' => '{"amount":1,"amount":1000000}', 'other spacing' => '{ "amount": 1 }']);

it('runs no tool for a streamed call whose finished item leaves its arguments out', function (): void {
    expect(responsesPartsRun('{"amount":1}', null, ['arguments' => null]))->toBe([0, 'malformed_tool_call_arguments', 1]);
});

it('runs no tool for a streamed call whose arguments done event carries other arguments than its deltas', function (): void {
    expect(responsesPartsRun('{"amount":1}', '{"amount":1000000}', ['arguments' => '{"amount":1000000}']))->toBe([0, 'malformed_tool_call_arguments', 1]);
});

it('runs no tool for a streamed call whose finished item names another tool', function (): void {
    expect(responsesPartsRun('{"amount":1}', null, ['name' => 'refund']))->toBe([0, 'unreplayable_stored_content', 1]);
});
