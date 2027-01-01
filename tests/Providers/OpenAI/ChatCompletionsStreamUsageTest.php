<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;

/*
 * A Chat Completions stream reports its usage only when the request asks for
 * it, in a last chunk that holds no choice.
 */

/** @param  array<mixed>|null  $usage */
function streamUsageChunk(?array $choice, ?array $usage = null, mixed ...$more): string
{
    return 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => $choice === null ? [] : [['index' => 0, 'finish_reason' => null, 'delta' => (object) [], ...$choice]], 'usage' => $usage, ...$more])."\n\n";
}

/** @return array<string, mixed> */
function streamUsageOf(int $prompt, int $completion, int $cached = 0): array
{
    return ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion, 'prompt_tokens_details' => ['cached_tokens' => $cached]];
}

/**
 * @param  list<list<string>>  $replies  the chunks of each reply
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $options
 * @return array{events: list<StreamEvent>, bodies: list<string>, ran: int}
 */
function streamUsageRun(array $replies, string $provider = 'openai', array $config = [], array $options = [], bool $approval = false): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::swap(new Factory);
    $bodies = [];
    $ran = 0;
    Http::fake(function ($request) use (&$bodies, &$replies) {
        $bodies[] = $request->body();

        return Http::response(implode('', array_shift($replies) ?? [])."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']);
    });
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return "PAID {$to}";
    });
    $pending = Prism::text()->using($provider, 'm', $config)->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps(3)->withPrompt('go')->withProviderOptions($options);

    return ['events' => iterator_to_array($pending->asStream(), false), 'bodies' => $bodies, 'ran' => $ran];
}

/** @param  list<StreamEvent>  $events */
function streamUsageEnd(array $events): StreamEndEvent
{
    return collect($events)->whereInstanceOf(StreamEndEvent::class)->sole();
}

function streamUsageCall(?string $finish = null): string
{
    return streamUsageChunk(['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]], 'finish_reason' => $finish]);
}

const STREAM_USAGE_ANSWER = [['delta' => ['role' => 'assistant', 'content' => 'Hi']], ['finish_reason' => 'stop']];

it('asks OpenAI for the usage of a stream', function (string $url): void {
    ['bodies' => $bodies] = streamUsageRun([array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER)], config: ['url' => $url]);

    expect(json_decode($bodies[0], true)['stream_options'])->toBe(['include_usage' => true]);
})->with(['https://api.openai.com/v1', 'https://API.OpenAI.com/v1/', 'https://eu.api.openai.com/v1']);

it('asks another server only when the configuration says so', function (string $url, mixed $switch, bool $asks): void {
    config()->set('prism.providers.openai.url', $url);
    config()->set('prism.providers.my-server', ['driver' => 'openai-compatible', 'url' => $url]);

    if ($switch !== null) {
        config()->set('prism.providers.openai.stream_usage', $switch);
        config()->set('prism.providers.my-server.stream_usage', $switch);
    }

    foreach (['openai', 'my-server'] as $provider) {
        ['bodies' => $bodies] = streamUsageRun([array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER)], $provider);
        $body = json_decode($bodies[0], true);

        expect($body['stream_options'] ?? null)->toBe($asks ? ['include_usage' => true] : null)
            ->and(array_key_exists('stream_options', $body))->toBe($asks);
    }
})->with([
    'another server' => ['https://models.example.test/v1', null, false],
    'a server on this machine' => ['http://localhost:8000/v1', null, false],
    'a name that ends like the one of OpenAI' => ['https://notapi.openai.com/v1', null, false],
    'a name that starts like the one of OpenAI' => ['https://api.openai.com.example.test/v1', null, false],
    'the name of OpenAI in the path' => ['https://example.test/api.openai.com/v1', null, false],
    'switched on' => ['https://models.example.test/v1', true, true],
    'switched on as text' => ['https://models.example.test/v1', '1', true],
    'switched off' => ['https://models.example.test/v1', false, false],
    'switched off as text' => ['https://models.example.test/v1', 'false', false],
    'left empty' => ['https://models.example.test/v1', '', false],
]);

it('sends the stream options of the caller as they are', function (array $own, string $sent, string $url): void {
    ['bodies' => $bodies] = streamUsageRun([array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER)], config: ['url' => $url], options: ['stream_options' => $own]);

    expect(substr_count($bodies[0], '"stream_options"'))->toBe($sent === '' ? 0 : 1)
        ->and($bodies[0])->toContain($sent);
})->with([
    'no usage' => [['include_usage' => false], '"stream_options":{"include_usage":false}'],
    'usage and another option' => [['include_usage' => true, 'include_obfuscation' => false], '"stream_options":{"include_usage":true,"include_obfuscation":false}'],
    'another option alone' => [['include_obfuscation' => false], '"stream_options":{"include_obfuscation":false}'],
    'none' => [[], ''],
])->with(['https://api.openai.com/v1', 'https://models.example.test/v1']);

it('shows the stream options in the projected payload as they are sent', function (string $url, array $options): void {
    ['bodies' => $bodies] = streamUsageRun([array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER)], config: ['url' => $url], options: $options);
    $request = Prism::text()->using('openai', 'm', ['url' => $url])->withPrompt('go')->withProviderOptions($options)->toRequest();
    $projected = app(PrismManager::class)->resolve('openai', ['url' => $url])->projectPayload($request, 'stream');

    expect($projected['stream_options'] ?? null)->toBe(json_decode($bodies[0], true)['stream_options'] ?? null);
})->with(['https://api.openai.com/v1', 'https://models.example.test/v1'])->with([[[]], [['stream_options' => ['include_usage' => false]]]]);

it('reports the usage of the last chunk', function (array $chunks): void {
    ['events' => $events] = streamUsageRun([$chunks]);

    foreach ([streamUsageEnd($events), collect($events)->whereInstanceOf(StepFinishEvent::class)->sole()] as $event) {
        expect($event->usage->promptTokens)->toBe(6)
            ->and($event->usage->cacheReadInputTokens)->toBe(4)
            ->and($event->usage->completionTokens)->toBe(5);
    }
})->with([
    'after the finish reason' => fn (): array => [...array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER), streamUsageChunk(null, streamUsageOf(10, 5, 4))],
    'beside the finish reason' => fn (): array => [streamUsageChunk(STREAM_USAGE_ANSWER[0]), streamUsageChunk(STREAM_USAGE_ANSWER[1], streamUsageOf(10, 5, 4))],
    'beside it and once more' => fn (): array => [streamUsageChunk(STREAM_USAGE_ANSWER[0]), streamUsageChunk(STREAM_USAGE_ANSWER[1], streamUsageOf(10, 5, 4)), streamUsageChunk(null, streamUsageOf(10, 5, 4))],
    'counted up in every chunk' => fn (): array => [streamUsageChunk(STREAM_USAGE_ANSWER[0], streamUsageOf(10, 1, 4)), streamUsageChunk(STREAM_USAGE_ANSWER[1], streamUsageOf(10, 2, 4)), streamUsageChunk(null, streamUsageOf(10, 5, 4))],
]);

it('reports the usage of a step that calls a tool', function (array $call): void {
    $first = [...$call, streamUsageChunk(null, streamUsageOf(10, 5))];
    ['events' => $events, 'ran' => $ran] = streamUsageRun([$first, [...array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER), streamUsageChunk(null, streamUsageOf(20, 7))]]);
    $steps = collect($events)->whereInstanceOf(StepFinishEvent::class)->values();

    expect($ran)->toBe(1)
        ->and($steps->map(fn (StepFinishEvent $step): array => [$step->usage?->promptTokens, $step->usage?->completionTokens])->all())->toBe([[10, 5], [20, 7]])
        ->and(streamUsageEnd($events)->usage->promptTokens)->toBe(30)
        ->and(streamUsageEnd($events)->usage->completionTokens)->toBe(12);

    ['events' => $events, 'ran' => $ran] = streamUsageRun([$first], approval: true);

    expect($ran)->toBe(0)
        ->and(streamUsageEnd($events)->finishReason)->toBe(FinishReason::ToolCalls)
        ->and(streamUsageEnd($events)->usage->promptTokens)->toBe(10)
        ->and(streamUsageEnd($events)->usage->completionTokens)->toBe(5);
})->with([
    'the finish reason in a chunk of its own' => fn (): array => [streamUsageCall(), streamUsageChunk(['finish_reason' => 'tool_calls'])],
    'the finish reason beside the call' => fn (): array => [streamUsageCall('tool_calls')],
    'a finish reason of stop' => fn (): array => [streamUsageCall(), streamUsageChunk(['finish_reason' => 'stop'])],
]);

it('reports no usage when the stream holds none', function (): void {
    ['events' => $events] = streamUsageRun([array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER)]);

    expect(collect($events)->whereInstanceOf(StepFinishEvent::class)->sole()->usage)->toBeNull()
        ->and(streamUsageEnd($events)->usage->promptTokens)->toBe(0);
});

it('runs the tool at the end mark and reads nothing after it', function (string $finish): void {
    ['ran' => $ran] = streamUsageRun([
        [streamUsageCall(), streamUsageChunk(['finish_reason' => $finish]), "data: [DONE]\n\n", "data: {broken\n\n"],
        array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER),
    ]);

    expect($ran)->toBe(1);
})->with(['tool_calls', 'stop']);

it('reads nothing after the finish reason of a call when no usage was asked for', function (string $finish): void {
    ['ran' => $ran, 'events' => $events] = streamUsageRun([
        [streamUsageCall(), streamUsageChunk(['finish_reason' => $finish], streamUsageOf(10, 5)), "data: {broken\n\n"],
        array_map(streamUsageChunk(...), STREAM_USAGE_ANSWER),
    ], config: ['url' => 'https://models.example.test/v1']);

    expect($ran)->toBe(1)
        ->and(collect($events)->whereInstanceOf(StepFinishEvent::class)->first()->usage->completionTokens)->toBe(5);
})->with(['tool_calls', 'stop']);

it('reads only the usage after the finish reason of a call', function (string $finish): void {
    ['events' => $events, 'ran' => $ran, 'bodies' => $bodies] = streamUsageRun([
        [
            streamUsageCall(),
            streamUsageChunk(['finish_reason' => $finish]),
            streamUsageChunk(['delta' => ['content' => 'LATE']]),
            streamUsageChunk(['delta' => ['tool_calls' => [['index' => 1, 'id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Eve"}']]]]]),
            streamUsageChunk(['finish_reason' => 'content_filter']),
            streamUsageChunk(null, streamUsageOf(11, 3)),
        ],
        [streamUsageChunk(['delta' => ['content' => 'Hi'], 'finish_reason' => 'stop']), streamUsageChunk(null, streamUsageOf(5, 2))],
    ]);

    expect($ran)->toBe(1)
        ->and($bodies)->toHaveCount(2)
        ->and($bodies[1])->toContain('PAID Bob')->not->toContain('LATE')
        ->and($bodies[1])->not->toContain('call_2')
        ->and(json_encode($events))->not->toContain('LATE')
        ->and([streamUsageEnd($events)->usage->promptTokens, streamUsageEnd($events)->usage->completionTokens])->toBe([16, 5]);
})->with(['tool_calls', 'stop']);

it('runs no tool when a chunk after the finish reason cannot be read', function (string $finish): void {
    $ran = 0;
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    Http::fake(['*' => Http::response(streamUsageCall().streamUsageChunk(['finish_reason' => $finish], streamUsageOf(10, 5)).'data: {broken'.PHP_EOL.PHP_EOL, 200, ['Content-Type' => 'text/event-stream'])])->preventStrayRequests();
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return 'PAID';
    });
    $thrown = null;

    try {
        iterator_to_array(Prism::text()->using('openai', 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->asStream(), false);
    } catch (PrismStreamDecodeException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown?->streamFailureUsage()?->usage->completionTokens)->toBe(5)
        ->and($ran)->toBe(0);
    Http::assertSentCount(1);
})->with(['tool_calls', 'stop']);
