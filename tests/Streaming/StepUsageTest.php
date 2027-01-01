<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

/*
 * A stream may report its usage with any chunk and more than once. The last
 * report is the usage of the step, and the steps add up to the total.
 */

const STEP_USAGE_CHAT = ['azure', 'azure v1', 'deepseek', 'groq', 'mistral', 'openai', 'openrouter', 'requesty', 'xai', 'z'];

const STEP_USAGE_PROVIDERS = [...STEP_USAGE_CHAT, 'qwen', 'gemini', 'vertex'];

/** An `https` transport in this process. It opens no connection and refuses any other address. */
class StepUsageTransport
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    public static array $replies = [];

    private string $reply = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        $this->reply = (string) array_shift(self::$replies);

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr($this->reply, $this->position, $count);
        $this->position += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->reply);
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/**
 * One chunk of a stream.
 *
 * @param  'text'|'call'|'end'|'none'|'error'  $holds
 * @param  array{int, int}|null  $usage
 */
function stepUsageChunk(string $provider, string $holds, ?string $finish = null, ?array $usage = null): string
{
    if ($provider === 'gemini' || $provider === 'vertex') {
        $part = match ($holds) {
            'text' => [['text' => 'Hi']],
            'call' => [['functionCall' => ['name' => 'pay', 'args' => ['to' => 'Bob']]]],
            default => [],
        };
        $chunk = [
            'candidates' => $holds === 'none' || $holds === 'error' ? [] : [['content' => ['role' => 'model', 'parts' => $part], ...($finish === null ? [] : ['finishReason' => 'STOP'])]],
            'modelVersion' => 'm',
            ...($usage === null ? [] : ['usageMetadata' => ['promptTokenCount' => $usage[0], 'candidatesTokenCount' => $usage[1]]]),
        ];
    } else {
        $delta = match ($holds) {
            'text' => ['content' => 'Hi'],
            'call' => ['content' => '', 'tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"to":"Bob"}']]]],
            default => ['content' => ''],
        };
        $chunk = $provider === 'qwen'
            ? ['request_id' => 'r', 'output' => ['choices' => in_array($holds, ['none', 'error'], true) ? [] : [['message' => ['role' => 'assistant', ...$delta], 'finish_reason' => $finish ?? 'null']]]]
            : ['id' => 'c', 'model' => 'm', 'choices' => in_array($holds, ['none', 'error'], true) ? [] : [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];

        if ($usage !== null) {
            $chunk['usage'] = ['prompt_tokens' => $usage[0], 'completion_tokens' => $usage[1], 'input_tokens' => $usage[0], 'output_tokens' => $usage[1], 'total_tokens' => array_sum($usage)];
        }
    }

    return 'data: '.json_encode([...$chunk, ...($holds === 'error' ? ['error' => ['message' => 'overloaded', 'type' => 't']] : [])])."\n\n";
}

/**
 * @param  list<list<string>>  $replies  the chunks of each reply
 * @return array{total: array{int|null, int|null}, steps: list<array{int|null, int|null}>, errors: int, ran: int, text: string, sent: int, finish: FinishReason}
 */
function stepUsageRun(string $provider, array $replies, bool $approval = false, int $maxSteps = 3): array
{
    $name = $provider === 'azure v1' ? 'azure' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 'fake');
    config()->set('prism.providers.azure.url', $provider === 'azure v1' ? 'https://offline.invalid/openai/v1' : 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');
    config()->set('prism.providers.z.url', 'https://z.example.test');

    if ($provider === 'azure v1') {
        config()->set('prism.providers.azure.api_version', 'v1');
    }

    $sent = count($replies);
    $mark = in_array($provider, ['qwen', 'gemini', 'vertex'], true) ? '' : "data: [DONE]\n\n";
    $bodies = array_map(fn (array $chunks): string => implode('', $chunks).$mark, $replies);
    StepUsageTransport::$replies = $bodies;
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use (&$bodies) {
        return Http::response((string) array_shift($bodies), 200, ['Content-Type' => 'text/event-stream']);
    });
    $ran = 0;
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return 'PAID';
    });

    if ($provider === 'azure v1') {
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', StepUsageTransport::class);
    }

    try {
        $events = iterator_to_array(Prism::text()->using($name, 'm')->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps($maxSteps)->withPrompt('go')->asStream(), false);
    } finally {
        if ($provider === 'azure v1') {
            stream_wrapper_restore('https');
        }
    }

    $end = collect($events)->whereInstanceOf(StreamEndEvent::class)->sole();

    return [
        'total' => [$end->usage?->promptTokens, $end->usage?->completionTokens],
        'steps' => collect($events)->whereInstanceOf(StepFinishEvent::class)->map(fn (StepFinishEvent $step): array => [$step->usage?->promptTokens, $step->usage?->completionTokens])->values()->all(),
        'errors' => collect($events)->whereInstanceOf(ErrorEvent::class)->count(),
        'ran' => $ran,
        'text' => collect($events)->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''),
        'sent' => $sent - count($provider === 'azure v1' ? StepUsageTransport::$replies : $bodies),
        'finish' => $end->finishReason,
    ];
}

/** An Azure stream has no events for its steps, except for one that waits. */
function stepUsageSteps(string $provider, array $steps): array
{
    return in_array($provider, ['azure', 'azure v1'], true) ? [] : $steps;
}

/** @return list<string> */
function stepUsageReply(string $provider, string $holds, string $shape): array
{
    $finish = $holds === 'call' ? 'tool_calls' : 'stop';

    return match ($shape) {
        'in a chunk of its own' => [stepUsageChunk($provider, $holds), stepUsageChunk($provider, 'end', $finish), stepUsageChunk($provider, 'none', null, [10, 5])],
        'in a chunk of its own, the end beside the content' => [stepUsageChunk($provider, $holds, $finish), stepUsageChunk($provider, 'none', null, [10, 5])],
        'beside the end' => [stepUsageChunk($provider, $holds), stepUsageChunk($provider, 'end', $finish, [10, 5])],
        'beside the content and the end' => [stepUsageChunk($provider, $holds, $finish, [10, 5])],
        'beside the content before the end' => [stepUsageChunk($provider, $holds, null, [10, 5]), stepUsageChunk($provider, 'end', $finish)],
        'counted up in every chunk' => [stepUsageChunk($provider, 'text', null, [10, 1]), stepUsageChunk($provider, $holds, null, [10, 3]), stepUsageChunk($provider, 'end', $finish, [10, 5]), stepUsageChunk($provider, 'none', null, [10, 5])],
    };
}

dataset('places of the usage', [
    'in a chunk of its own',
    'in a chunk of its own, the end beside the content',
    'beside the end',
    'beside the content and the end',
    'beside the content before the end',
    'counted up in every chunk',
]);

it('reports the usage of a reply with text once', function (string $provider, string $shape): void {
    $run = stepUsageRun($provider, [stepUsageReply($provider, 'text', $shape)]);

    expect($run['total'])->toBe([10, 5])
        ->and($run['steps'])->toBe(stepUsageSteps($provider, [[10, 5]]))
        ->and($run['errors'])->toBe(0);
})->with(STEP_USAGE_PROVIDERS)->with('places of the usage');

it('reports the usage of each step and adds the steps up', function (string $provider, string $shape): void {
    $run = stepUsageRun($provider, [
        stepUsageReply($provider, 'call', $shape),
        stepUsageReply($provider, 'call', $shape),
        [stepUsageChunk($provider, 'text', null, [20, 2]), stepUsageChunk($provider, 'end', 'stop', [20, 7])],
    ]);

    expect($run['ran'])->toBe(2)
        ->and($run['total'])->toBe([40, 17])
        ->and($run['steps'])->toBe(stepUsageSteps($provider, [[10, 5], [10, 5], [20, 7]]))
        ->and($run['errors'])->toBe(0);
})->with(STEP_USAGE_PROVIDERS)->with('places of the usage');

it('reports the usage of a step that waits for an approval', function (string $provider, string $shape): void {
    $run = stepUsageRun($provider, [stepUsageReply($provider, 'call', $shape)], approval: true);

    expect($run['ran'])->toBe(0)
        ->and($run['finish'])->toBe(FinishReason::ToolCalls)
        ->and($run['total'])->toBe([10, 5])
        ->and($run['steps'])->toBe([[10, 5]]);
})->with(STEP_USAGE_PROVIDERS)->with('places of the usage');

it('reports the last usage of a reply that failed', function (string $provider, array $after): void {
    $run = stepUsageRun($provider, [[
        stepUsageChunk($provider, 'text', null, [10, 1]),
        stepUsageChunk($provider, 'text', null, [10, 5]),
        stepUsageChunk($provider, 'error'),
        ...array_map(fn (array $usage): string => stepUsageChunk($provider, 'none', null, $usage), $after),
    ]]);

    expect($run['errors'])->toBe(1)
        ->and($run['finish'])->toBe(FinishReason::Error)
        ->and($run['total'])->toBe($after[0] ?? [10, 5]);
})->with(STEP_USAGE_PROVIDERS)->with(['before the error' => [[]], 'after the error' => [[[10, 6]]]]);

it('reads nothing of Azure and Requesty after the end mark', function (string $provider): void {
    $run = stepUsageRun($provider, [
        [stepUsageChunk($provider, 'call'), stepUsageChunk($provider, 'end', 'tool_calls', [10, 5]), "data: [DONE]\n\n", "data: {broken\n\n"],
        [stepUsageChunk($provider, 'text', 'stop', [20, 7])],
    ]);

    expect($run['ran'])->toBe(1)->and($run['total'])->toBe([30, 12]);
})->with(['azure', 'azure v1', 'requesty']);

it('stops after the last allowed step and asks no more', function (string $provider, string $shape, int $maxSteps): void {
    $run = stepUsageRun($provider, array_fill(0, 4, stepUsageReply($provider, 'call', $shape)), maxSteps: $maxSteps);

    expect($run['ran'])->toBe($maxSteps)
        ->and($run['sent'])->toBe($maxSteps)
        ->and($run['errors'])->toBe(0)
        ->and($run['total'])->toBe([10 * $maxSteps, 5 * $maxSteps]);
})->with(STEP_USAGE_PROVIDERS)->with(['in a chunk of its own', 'beside the content and the end'])->with([1, 2, 3]);

it('reads only the usage after the end of a reply with a call', function (string $provider, string $shape): void {
    $run = stepUsageRun($provider, [
        [...stepUsageReply($provider, 'call', $shape), stepUsageChunk($provider, 'text'), stepUsageChunk($provider, 'call'), stepUsageChunk($provider, 'none', null, [10, 6])],
        [stepUsageChunk($provider, 'text', 'stop', [20, 7])],
    ]);

    expect($run['ran'])->toBe(1)
        ->and($run['text'])->toBe('Hi')
        ->and($run['total'])->toBe([30, 13]);
})->with(['azure', 'azure v1', 'qwen', 'requesty', 'vertex'])->with(['beside the end', 'beside the content and the end']);
