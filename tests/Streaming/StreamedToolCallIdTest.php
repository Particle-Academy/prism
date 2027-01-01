<?php

declare(strict_types=1);

namespace Tests\Streaming;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;

/**
 * Streams one step per list of `tool_calls` deltas, each in its own chunk, then a final step.
 *
 * @param  array<int, array<string, mixed>>  $deltas
 * @return Collection<int, StreamEvent>
 */
function streamToolCallDeltas(string $provider, array $deltas): Collection
{
    config()->set("prism.providers.{$provider}.api_key", 'test-key');

    $chunk = fn (array $delta, ?string $finishReason = null): string => 'data: '.json_encode([
        'id' => 'chatcmpl-1',
        'model' => 'test-model',
        'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]],
    ])."\n\n";

    Http::fake([
        '*' => Http::sequence()
            ->push(
                collect($deltas)->map(fn (array $delta): string => $chunk(['tool_calls' => [$delta]]))->implode('')
                    .$chunk(['content' => ''], 'tool_calls')."data: [DONE]\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            )
            ->push($chunk(['content' => 'Done'], 'stop')."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']),
    ])->preventStrayRequests();

    return collect(iterator_to_array(Prism::text()
        ->using($provider, 'test-model')
        ->withTools([
            Tool::as('get_weather')
                ->for('Get the weather for a city')
                ->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withMaxSteps(2)
        ->withPrompt('What is the weather?')
        ->asStream(), false));
}

dataset('providers that stream tool call deltas', ['deepseek', 'mistral', 'openrouter', 'xai', 'z']);

it('keeps the id of a tool call when later deltas have none', function (string $provider, array $laterFields): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => 0, 'id' => 'D681PevKs', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        ['index' => 0, ...$laterFields, 'function' => ['name' => '', 'arguments' => '"Detroit"}']],
    ]);

    $toolCall = $events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall;
    $toolResult = $events->whereInstanceOf(ToolResultEvent::class)->sole()->toolResult;

    expect($toolCall->id)->toBe('D681PevKs')
        ->and($toolCall->name)->toBe('get_weather')
        ->and($toolCall->arguments())->toBe(['city' => 'Detroit'])
        ->and($toolResult->toolCallId)->toBe('D681PevKs')
        ->and($toolResult->result)->toBe('Sunny in Detroit');
})->with('providers that stream tool call deltas')->with([
    'no id' => [[]],
    'an empty id' => [['id' => '']],
    'a null id' => [['id' => null]],
]);

it('gives each tool call its own id when the provider sends none', function (string $provider, array $idFields): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => 0, ...$idFields, 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Detroit"}']],
        ['index' => 1, ...$idFields, 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Paris"}']],
    ]);

    $ids = $events->whereInstanceOf(ToolCallEvent::class)->map->toolCall->map->id->values()->all();
    $results = $events->whereInstanceOf(ToolResultEvent::class)->map->toolResult->values();
    $messages = Http::recorded()[1][0]->data()['messages'];

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toBeString()->not->toBe('')
        ->and($ids[1])->toBeString()->not->toBe('')
        ->and($ids[0])->not->toBe($ids[1])
        ->and($results->map->toolCallId->all())->toBe($ids)
        ->and($results->map->result->all())->toBe(['Sunny in Detroit', 'Sunny in Paris'])
        ->and(collect($messages)->firstWhere('role', 'assistant')['tool_calls'])->sequence(
            fn ($toolCall) => $toolCall->id->toBe($ids[0]),
            fn ($toolCall) => $toolCall->id->toBe($ids[1]),
        )
        ->and(collect($messages)->where('role', 'tool')->pluck('tool_call_id')->all())->toBe($ids);
})->with('providers that stream tool call deltas')->with([
    'no id' => [[]],
    'an empty id' => [['id' => '']],
    'a null id' => [['id' => null]],
]);

it('starts a new tool call when another id arrives at the same index', function (string $provider): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => 0, 'id' => 'D681PevKs', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Detroit"}']],
        ['index' => 0, 'id' => 'a7Bx92LqT', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Paris"}']],
    ]);

    $toolCalls = $events->whereInstanceOf(ToolCallEvent::class)->map->toolCall->values();

    expect($toolCalls->map->id->all())->toBe(['D681PevKs', 'a7Bx92LqT'])
        ->and($toolCalls->map(fn ($toolCall): array => $toolCall->arguments())->all())->toBe([['city' => 'Detroit'], ['city' => 'Paris']]);
})->with('providers that stream tool call deltas');

it('adds a later delta to the last tool call at its index', function (string $provider, array $laterFields): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => 0, 'id' => 'D681PevKs', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Detroit"}']],
        ['index' => 0, 'id' => 'a7Bx92LqT', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        ['index' => 0, ...$laterFields, 'function' => ['arguments' => '"Paris"}']],
    ]);

    $toolCalls = $events->whereInstanceOf(ToolCallEvent::class)->map->toolCall->values();

    expect($toolCalls->map->id->all())->toBe(['D681PevKs', 'a7Bx92LqT'])
        ->and($toolCalls->map(fn ($toolCall): array => $toolCall->arguments())->all())->toBe([['city' => 'Detroit'], ['city' => 'Paris']]);
})->with('providers that stream tool call deltas')->with([
    'no id' => [[]],
    'an empty id' => [['id' => '']],
    'the same id' => [['id' => 'a7Bx92LqT']],
]);

it('takes the id of a tool call from a later delta', function (string $provider): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => 0, 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        ['index' => 0, 'id' => 'D681PevKs', 'function' => ['arguments' => '"Detroit"}']],
    ]);

    $toolCall = $events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall;

    expect($toolCall->id)->toBe('D681PevKs')
        ->and($toolCall->arguments())->toBe(['city' => 'Detroit']);
})->with('providers that stream tool call deltas');

it('streams an OpenRouter tool call without an index', function (array $indexFields): void {
    $events = streamToolCallDeltas('openrouter', [
        [...$indexFields, 'id' => 'D681PevKs', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        [...$indexFields, 'function' => ['arguments' => '"Detroit"}']],
    ]);

    $toolCall = $events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall;

    expect($toolCall->id)->toBe('D681PevKs')
        ->and($toolCall->arguments())->toBe(['city' => 'Detroit']);
})->with([
    'no index' => [[]],
    'a null index' => [['index' => null]],
]);

it('takes a number as id and a numeric string as index', function (string $provider): void {
    $events = streamToolCallDeltas($provider, [
        ['index' => '0', 'id' => 12345, 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        ['index' => 0, 'id' => '12345', 'function' => ['arguments' => '"Detroit"}']],
    ]);

    $toolCall = $events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall;

    expect($toolCall->id)->toBe('12345')
        ->and($toolCall->arguments())->toBe(['city' => 'Detroit']);
})->with('providers that stream tool call deltas');

it('reads the id "null" from Mistral as no id', function (): void {
    $events = streamToolCallDeltas('mistral', [
        ['index' => 0, 'id' => 'D681PevKs', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
        ['index' => 0, 'id' => 'null', 'function' => ['name' => '', 'arguments' => '"Detroit"}']],
    ]);

    $toolCall = $events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall;

    expect($toolCall->id)->toBe('D681PevKs')
        ->and($toolCall->arguments())->toBe(['city' => 'Detroit']);
});

it('keeps two Ollama tool calls with the same index apart', function (): void {
    $chunk = fn (array $toolCalls, bool $done = false): string => json_encode([
        'model' => 'qwen3:14b',
        'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls],
        'done' => $done,
        ...$done ? ['done_reason' => 'stop'] : [],
    ])."\n";

    Http::fakeSequence()->push(
        $chunk([['id' => 'call_1', 'function' => ['index' => 0, 'name' => 'get_weather', 'arguments' => ['city' => 'Detroit']]]])
        .$chunk([['id' => 'call_2', 'function' => ['index' => 0, 'name' => 'get_weather', 'arguments' => '{"city":']]])
        .$chunk([['function' => ['index' => 0, 'arguments' => '"Paris"}']]])
        .$chunk([], true)
    );

    $events = collect(iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('get_weather')
                ->for('Get the weather for a city')
                ->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withPrompt('What is the weather?')
        ->asStream(), false));

    $toolCalls = $events->whereInstanceOf(ToolCallEvent::class)->map->toolCall->values();

    expect($toolCalls->map->id->all())->toBe(['call_1', 'call_2'])
        ->and($toolCalls->map(fn ($toolCall): array => $toolCall->arguments())->all())->toBe([['city' => 'Detroit'], ['city' => 'Paris']]);
});

it('generates ids that Mistral accepts', function (): void {
    $events = streamToolCallDeltas('mistral', [
        ['index' => 0, 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Detroit"}']],
    ]);

    expect($events->whereInstanceOf(ToolCallEvent::class)->sole()->toolCall->id)->toMatch('/^[a-zA-Z0-9]{9}$/');
});

it('gives each Ollama tool call its own id when Ollama sends none', function (): void {
    $chunk = fn (array $message, bool $done = false): string => json_encode([
        'model' => 'qwen3:14b',
        'message' => ['role' => 'assistant', 'content' => '', ...$message],
        'done' => $done,
        ...$done ? ['done_reason' => 'stop'] : [],
    ])."\n";

    Http::fakeSequence()->push(
        $chunk(['tool_calls' => [
            ['function' => ['name' => 'get_weather', 'arguments' => ['city' => 'Detroit']]],
            ['function' => ['name' => 'get_weather', 'arguments' => ['city' => 'Paris']]],
        ]]).$chunk([], true)
    );

    $events = collect(iterator_to_array(Prism::text()
        ->using('ollama', 'qwen3:14b')
        ->withTools([
            Tool::as('get_weather')
                ->for('Get the weather for a city')
                ->withStringParameter('city', 'The city')
                ->using(fn (string $city): string => "Sunny in {$city}"),
        ])
        ->withPrompt('What is the weather?')
        ->asStream(), false));

    $ids = $events->whereInstanceOf(ToolCallEvent::class)->map->toolCall->map->id->values()->all();

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->not->toBe('')
        ->and($ids[0])->not->toBe($ids[1])
        ->and($events->whereInstanceOf(ToolResultEvent::class)->map->toolResult->map->toolCallId->values()->all())->toBe($ids);
});
