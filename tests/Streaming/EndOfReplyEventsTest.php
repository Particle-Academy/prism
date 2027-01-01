<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;

/**
 * @param  list<string>  $bodies
 * @return array{text: string, errors: int, thoughts: int, ran: int, usage: array{int|null, int|null}}
 */
function endOfReplySend(string $provider, array $bodies): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    Http::preventStrayRequests();
    Http::fake(function () use (&$bodies) {
        return Http::response((string) array_shift($bodies), 200, ['Content-Type' => 'text/event-stream']);
    });

    $ran = 0;
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return 'PAID';
    });

    $events = collect(iterator_to_array(Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(2)->withPrompt('go')->asStream(), false));
    $end = $events->whereInstanceOf(StreamEndEvent::class)->sole();

    return [
        'text' => $events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''),
        'errors' => $events->whereInstanceOf(ErrorEvent::class)->count(),
        'thoughts' => $events->whereInstanceOf(ThinkingCompleteEvent::class)->count(),
        'ran' => $ran,
        'usage' => [$end->usage?->promptTokens, $end->usage?->completionTokens],
    ];
}

/** @param  list<array<string, mixed>>  $chunks */
function endOfReplyBody(array $chunks): string
{
    return implode('', array_map(fn (array $chunk): string => 'data: '.json_encode(['id' => 'c', 'model' => 'm', ...$chunk])."\n\n", $chunks))."data: [DONE]\n\n";
}

/**
 * @param  array<string, mixed>  $delta
 * @return array<string, mixed>
 */
function endOfReplyChoice(array $delta, ?string $finish = null): array
{
    return ['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];
}

it('closes the thinking before a call once', function (bool $ownChunk): void {
    $call = ['tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]];

    $sent = endOfReplySend('requesty', [
        endOfReplyBody([
            endOfReplyChoice(['reasoning' => 'Let me see.']),
            ...($ownChunk ? [endOfReplyChoice($call), endOfReplyChoice([], 'tool_calls')] : [endOfReplyChoice($call, 'tool_calls')]),
        ]),
        endOfReplyBody([endOfReplyChoice(['content' => 'Done'], 'stop')]),
    ]);

    expect([$sent['thoughts'], $sent['ran'], $sent['text'], $sent['errors']])->toBe([1, 1, 'Done', 0]);
})->with(['the end beside the call' => false, 'the end in a chunk of its own' => true]);

it('reads no text after the end of an OpenRouter reply, only its usage', function (): void {
    $sent = endOfReplySend('openrouter', [endOfReplyBody([
        endOfReplyChoice(['content' => 'Hi'], 'stop'),
        endOfReplyChoice(['content' => ' again']),
        ['choices' => [], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
    ])]);

    expect([$sent['text'], $sent['errors'], $sent['usage']])->toBe(['Hi', 0, [10, 5]]);
});

it('reads on after an empty error in an Ollama stream', function (mixed $error): void {
    $lines = [
        ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'Hi'], 'done' => false, 'error' => $error],
        ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ' Bob'], 'done' => false],
        ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 10, 'eval_count' => 5],
    ];

    $sent = endOfReplySend('ollama', [implode('', array_map(fn (array $line): string => json_encode($line)."\n", $lines))]);

    expect([$sent['text'], $sent['errors'], $sent['usage']])->toBe(['Hi Bob', 0, [10, 5]]);
})->with(['an empty text' => '', 'an empty list' => [[]], 'an empty message' => [['message' => '']]]);
