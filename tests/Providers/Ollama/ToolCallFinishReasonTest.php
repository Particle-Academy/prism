<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Text\Response;
use Prism\Prism\Text\Step;
use Prism\Prism\Tool as PrismTool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/*
 * The finish reason of a step says whether its calls were handled, whatever
 * word the provider ended the reply with.
 */

/** Ollama ends a reply with calls as it ends an answer. */
function ollamaReply(bool $call, string $reason = 'stop'): array
{
    return [
        'model' => 'm', 'created_at' => '2026-01-01T00:00:00Z', 'done_reason' => $reason, 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1,
        'message' => ['role' => 'assistant', ...($call ? ['content' => '', 'tool_calls' => [['function' => ['name' => 'pay', 'arguments' => ['to' => 'Bob']]]]] : ['content' => 'done'])],
    ];
}

/** @param  list<object>  $messages */
function ollamaAsk(PrismTool $tool, int $maxSteps, array $messages = []): Response
{
    config()->set('prism.providers.ollama.url', 'http://localhost:11434');

    return Prism::text()->using('ollama', 'm')->withTools([$tool])->withMaxSteps($maxSteps)
        ->withMessages($messages === [] ? [new UserMessage('pay Bob')] : $messages)->asText();
}

function payingTool(): PrismTool
{
    return Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => "PAID_{$to}");
}

it('reports ToolCalls for a step of Ollama that ran its calls', function (): void {
    Http::fakeSequence()->push(ollamaReply(true))->push(ollamaReply(false));

    $response = ollamaAsk(payingTool(), 3);

    expect($response->steps->map(fn (Step $step): FinishReason => $step->finishReason)->all())->toBe([FinishReason::ToolCalls, FinishReason::Stop])
        ->and($response->finishReason)->toBe(FinishReason::Stop)
        ->and($response->text)->toBe('done');
});

it('reports ToolCalls when the steps of Ollama run out on a call', function (): void {
    Http::fakeSequence()->push(ollamaReply(true));

    $response = ollamaAsk(payingTool(), 1);

    expect($response->finishReason)->toBe(FinishReason::ToolCalls)
        ->and($response->toolResults[0]->result)->toBe('PAID_Bob');
});

it('reports ToolCalls for a step of Ollama that waits, and goes on after the answer', function (): void {
    Http::fakeSequence()->push(ollamaReply(true))->push(ollamaReply(false));

    $waiting = ollamaAsk(payingTool()->requiresApproval(), 3);
    expect($waiting->finishReason)->toBe(FinishReason::ToolCalls);

    $approval = $waiting->steps->last()->toolApprovalRequests[0]->approvalId;
    $response = ollamaAsk(payingTool()->requiresApproval(), 3, [
        ...$waiting->messages->all(),
        new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($approval, true)]),
    ]);

    expect($response->finishReason)->toBe(FinishReason::Stop);
    Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'PAID_Bob'));
});

it('keeps the finish reason of a reply of Ollama that was cut off beside a call', function (): void {
    Http::fakeSequence()->push(ollamaReply(true, 'length'));

    $response = ollamaAsk(payingTool(), 3);

    expect($response->finishReason)->toBe(FinishReason::Length)
        ->and($response->toolResults)->toBe([]);
});
