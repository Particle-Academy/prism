<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;

/*
 * A call whose arguments could not be read is answered with a refusal, and
 * the next request sends it with no arguments. What the caller reads back
 * keeps the call as the model sent it, marked unusable, never as an empty
 * set of arguments.
 *
 * Driven through Prism::text() over faked HTTP, offline.
 */

function unusableReadBackReplies(string $provider, string $raw): array
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($provider === 'anthropic') {
        return [
            ['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'clock', 'input' => $raw]], 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => $usage],
            ['id' => 'm2', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => $usage],
        ];
    }

    return [
        ['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => $raw]]]]]]],
        ['id' => 'c2', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]]],
    ];
}

it('reads back a call with unreadable arguments marked unusable, never as no arguments', function (string $provider, string $raw): void {
    foreach (['anthropic', 'openai', 'mistral', 'groq'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'not-a-key');
    }
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    [$first, $second] = unusableReadBackReplies($provider, $raw);
    Http::fake(['*' => Http::sequence()->push($first)->push($second)]);
    $ran = 0;
    $tool = Tool::as('clock')->for('Clock')->withStringParameter('zone', 'Zone', false)->using(function () use (&$ran): string {
        $ran++;

        return 'noon';
    });

    $response = Prism::text()->using($provider, 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('Time?')->asText();

    $calls = collect($response->messages)->filter(fn ($m): bool => $m instanceof AssistantMessage)->flatMap(fn (AssistantMessage $m): array => $m->toolCalls)->values();
    $stepCalls = $response->steps->flatMap(fn ($step): array => collect($step->messages)->filter(fn ($m): bool => $m instanceof AssistantMessage)->flatMap(fn (AssistantMessage $m): array => $m->toolCalls)->all())->values();

    expect($ran)->toBe(0)
        ->and(Http::recorded())->toHaveCount(2)
        ->and($calls)->toHaveCount(1);

    foreach ([...$calls->all(), ...$stepCalls->all()] as $call) {
        // Recorded with the unusable-arguments marker, never as no arguments.
        expect($call->hadMalformedArguments())->toBeTrue()
            ->and($call->toArray()['arguments'])->not->toBe([])
            ->and($call->toArray()['arguments_malformed'] ?? null)->toBeTrue();
    }
})->with(['anthropic', 'openai', 'mistral', 'groq'])->with(['bracket' => ']', 'text' => 'RAW not json {']);
