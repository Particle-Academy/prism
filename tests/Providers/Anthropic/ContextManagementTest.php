<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Tool as PrismTool;

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'fake-key');
});

/**
 * @return array<string, mixed>
 */
function contextManagementOption(): array
{
    return ['edits' => [[
        'type' => 'clear_tool_uses_20250919',
        'trigger' => ['type' => 'input_tokens', 'value' => 30000],
        'keep' => ['type' => 'tool_uses', 'value' => 3],
    ]]];
}

/**
 * @return array<string, mixed>
 */
function contextManagementResult(): array
{
    return ['applied_edits' => [[
        'type' => 'clear_tool_uses_20250919',
        'cleared_tool_uses' => 8,
        'cleared_input_tokens' => 50000,
    ]]];
}

function contextManagementTool(): PrismTool
{
    return Tool::as('read_page')
        ->for('Read a page')
        ->withStringParameter('page', 'The page')
        ->using(fn (string $page): string => "Page {$page}");
}

/**
 * @param  array<int, array<string, mixed>>  $content
 * @param  array<string, mixed>|null  $contextManagement
 * @return array<string, mixed>
 */
function contextManagementMessage(array $content, string $stopReason, ?array $contextManagement): array
{
    return [
        'id' => 'msg_01ContextManagement',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => $content,
        'stop_reason' => $stopReason,
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
        ...($contextManagement === null ? [] : ['context_management' => $contextManagement]),
    ];
}

/**
 * A tool call whose request had tool results cleared, then an answer whose
 * request had nothing to clear.
 *
 * @return array<int, array<string, mixed>>
 */
function contextManagementToolLoop(): array
{
    return [
        contextManagementMessage(
            [['type' => 'tool_use', 'id' => 'toolu_01ReadPage', 'name' => 'read_page', 'input' => ['page' => '1']]],
            'tool_use',
            contextManagementResult(),
        ),
        contextManagementMessage([['type' => 'text', 'text' => 'Done.']], 'end_turn', ['applied_edits' => []]),
    ];
}

/**
 * @param  array<string, mixed>  $message
 */
function contextManagementSse(array $message): string
{
    $block = $message['content'][0];
    $isText = $block['type'] === 'text';

    $delta = ['type' => 'message_delta', 'delta' => ['stop_reason' => $message['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]];

    if (isset($message['context_management'])) {
        $delta['context_management'] = $message['context_management'];
    }

    $events = [
        ['type' => 'message_start', 'message' => ['content' => [], 'stop_reason' => null] + $message],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => $isText ? ['type' => 'text', 'text' => ''] : ['input' => new \stdClass] + $block],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => $isText
            ? ['type' => 'text_delta', 'text' => $block['text']]
            : ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]],
        ['type' => 'content_block_stop', 'index' => 0],
        $delta,
        ['type' => 'message_stop'],
    ];

    return implode('', array_map(
        fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n",
        $events,
    ));
}

function expectContextManagementOnEveryRequest(int $requests): void
{
    expect(Http::recorded())->toHaveCount($requests);

    Http::recorded()->each(function (array $exchange): void {
        /** @var Request $request */
        $request = $exchange[0];

        expect($request->data()['context_management'])->toBe(contextManagementOption());
        expect($request->header('anthropic-beta'))->toBe(['context-management-2025-06-27']);
    });
}

it('sends the edits on every step and reports what each step applied', function (): void {
    [$first, $second] = contextManagementToolLoop();
    Http::fake(['*' => Http::sequence()->push($first)->push($second)])->preventStrayRequests();

    $response = Prism::text()
        ->using('anthropic', 'claude-opus-5-5')
        ->withTools([contextManagementTool()])
        ->withMaxSteps(3)
        ->withPrompt('Read page 1.')
        ->withProviderOptions(['context_management' => contextManagementOption()])
        ->asText();

    expectContextManagementOnEveryRequest(2);

    expect($response->steps[0]->additionalContent['context_management'])->toBe(contextManagementResult());
    expect($response->steps[1]->additionalContent['context_management'])->toBe(['applied_edits' => []]);
    expect($response->additionalContent['context_management'])->toBe(['applied_edits' => []]);
});

it('sends the edits and reports them for structured requests', function (): void {
    Http::fake(['*' => Http::response(contextManagementMessage(
        [['type' => 'text', 'text' => '{"answer":"Done."}']],
        'end_turn',
        contextManagementResult(),
    ))])->preventStrayRequests();

    $response = Prism::structured()
        ->using('anthropic', 'claude-opus-5-5')
        ->withSchema(new ObjectSchema('output', 'The output', [new StringSchema('answer', 'The answer')], ['answer']))
        ->withPrompt('Read page 1.')
        ->withProviderOptions(['context_management' => contextManagementOption()])
        ->asStructured();

    expectContextManagementOnEveryRequest(1);

    expect($response->structured)->toBe(['answer' => 'Done.']);
    expect($response->additionalContent['context_management'])->toBe(contextManagementResult());
});

it('reports the edits of each step in a stream', function (): void {
    [$first, $second] = contextManagementToolLoop();
    unset($second['context_management']);

    Http::fake(['*' => Http::sequence()
        ->push(contextManagementSse($first), 200, ['Content-Type' => 'text/event-stream'])
        ->push(contextManagementSse($second), 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    $events = collect(iterator_to_array(Prism::text()
        ->using('anthropic', 'claude-opus-5-5')
        ->withTools([contextManagementTool()])
        ->withMaxSteps(3)
        ->withPrompt('Read page 1.')
        ->withProviderOptions(['context_management' => contextManagementOption()])
        ->asStream(), false));

    expectContextManagementOnEveryRequest(2);

    $steps = $events->whereInstanceOf(StepFinishEvent::class)->values();

    expect($steps)->toHaveCount(2);
    expect($steps[0]->additionalContent['context_management'])->toBe(contextManagementResult());
    expect($steps[1]->additionalContent)->not->toHaveKey('context_management');
    expect($events->last()->additionalContent)->not->toHaveKey('context_management');
});

it('carries the edits of the final step on the stream end event', function (): void {
    Http::fake(['*' => Http::response(
        contextManagementSse(contextManagementMessage([['type' => 'text', 'text' => 'Done.']], 'end_turn', contextManagementResult())),
        200,
        ['Content-Type' => 'text/event-stream'],
    )])->preventStrayRequests();

    $events = iterator_to_array(Prism::text()
        ->using('anthropic', 'claude-opus-5-5')
        ->withPrompt('Hello')
        ->withProviderOptions(['context_management' => contextManagementOption()])
        ->asStream(), false);

    expect(end($events)->additionalContent['context_management'])->toBe(contextManagementResult());
});

it('sends neither the field nor the beta header unless asked', function (): void {
    Http::fake(['*' => Http::response(contextManagementMessage([['type' => 'text', 'text' => 'Hi.']], 'end_turn', null))])
        ->preventStrayRequests();

    $response = Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('Hello')->asText();

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('context_management', $request->data())
        && ! $request->hasHeader('anthropic-beta'));
    expect($response->additionalContent)->not->toHaveKey('context_management');
});
