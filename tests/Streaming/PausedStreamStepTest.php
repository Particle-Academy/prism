<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Tool as PrismTool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/*
 * A streamed step that waits for a decision or for the client ends like every
 * other step with tool calls: it says why it ended, and it carries what the
 * provider needs back, so a conversation rebuilt from the stream goes on.
 */

/** The reasoning of the reply, as the provider wants it back. */
const PAUSED_REASONING = 'THE_REASONING_OF_THE_STEP';

/** @param  list<array<string, mixed>>  $events */
function pausedSse(array $events): string
{
    return implode('', array_map(fn (array $event): string => (isset($event['type']) ? "event: {$event['type']}\n" : '').'data: '.json_encode($event)."\n\n", $events));
}

/** A streamed reply: a call of the tool with reasoning before it, or a text. */
function pausedReply(string $provider, bool $callsTool): string
{
    $arguments = ['to' => 'Bob'];
    $json = '{"to":"Bob"}';
    $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $json]];
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];

    if ($provider === 'ollama') {
        $message = $callsTool ? ['content' => '', 'tool_calls' => [['function' => ['name' => 'pay', 'arguments' => $arguments]]]] : ['content' => 'done'];

        return json_encode(['model' => 'm', 'created_at' => '2026-01-01T00:00:00Z', 'message' => ['role' => 'assistant', ...$message], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if (in_array($provider, ['gemini', 'vertex'], true)) {
        $part = $callsTool ? ['functionCall' => ['name' => 'pay', 'args' => $arguments], 'thoughtSignature' => PAUSED_REASONING] : ['text' => 'done'];

        return pausedSse([['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2]]]);
    }

    if ($provider === 'qwen') {
        $message = $callsTool ? ['content' => '', 'reasoning_content' => PAUSED_REASONING, 'tool_calls' => [['index' => 0, ...$call]]] : ['content' => 'done'];

        return pausedSse([['output' => ['choices' => [['message' => ['role' => 'assistant', ...$message], 'finish_reason' => $callsTool ? 'tool_calls' : 'stop']]], 'usage' => $usage, 'request_id' => 'r']]);
    }

    if ($provider === 'openai') {
        $output = $callsTool
            ? [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => PAUSED_REASONING], ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => $json, 'status' => 'completed']]
            : [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];
        $response = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => $usage];
        $items = [];

        foreach ($output as $index => $item) {
            $items[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => $item];
            $items[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }

        return pausedSse([['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]], ...$items, ['type' => 'response.completed', 'response' => $response]]);
    }

    if ($provider === 'anthropic') {
        $blocks = $callsTool ? [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'hm']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => PAUSED_REASONING]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'call_1', 'name' => 'pay', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $json]],
            ['type' => 'content_block_stop', 'index' => 1],
        ] : [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
        ];

        return pausedSse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => $usage]],
            ...$blocks,
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $callsTool ? 'tool_use' : 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]);
    }

    $chunk = fn (array $choice): array => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
    $reasoning = $provider === 'openrouter'
        ? ['reasoning' => 'hm', 'reasoning_details' => [['type' => 'reasoning.encrypted', 'id' => 'rs_1', 'data' => PAUSED_REASONING, 'index' => 0]]]
        : ['reasoning_content' => PAUSED_REASONING];
    $chunks = $callsTool ? [
        $chunk(['delta' => ['role' => 'assistant', 'content' => '', ...$reasoning], 'finish_reason' => null]),
        $chunk(['delta' => ['tool_calls' => [['index' => 0, ...$call]]], 'finish_reason' => null]),
        $chunk(['delta' => (object) [], 'finish_reason' => 'tool_calls']),
    ] : [
        $chunk(['delta' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => null]),
        $chunk(['delta' => (object) [], 'finish_reason' => 'stop']),
    ];

    return pausedSse($chunks)."data: [DONE]\n\n";
}

/**
 * @param  list<object>  $messages
 * @param  list<bool>  $replies  whether each reply calls the tool
 * @param  list<string>  $bodies
 * @return list<StreamEvent>
 */
function pausedStream(string $provider, PrismTool $tool, array $messages, array $replies, array &$bodies): array
{
    foreach (['openai', 'anthropic', 'gemini', 'deepseek', 'groq', 'mistral', 'openrouter', 'qwen', 'requesty', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    config()->set('prism.providers.ollama.url', 'http://localhost:11434');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    $bodies = [];
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies, &$replies, $provider) {
        $bodies[] = $request->body();

        return Http::response(pausedReply($provider, (bool) array_shift($replies)), 200, ['Content-Type' => 'text/event-stream']);
    });

    return iterator_to_array(Prism::text()->using($provider === 'openai chat' ? 'openai' : $provider, 'm')
        ->withTools([$tool])->withMaxSteps(3)->withMessages($messages)->asStream(), false);
}

function pausedTool(): PrismTool
{
    return Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => "PAID_{$to}");
}

/** @param  list<StreamEvent>  $events */
function pausedFirstStep(array $events): ?StepFinishEvent
{
    return array_values(array_filter($events, fn (StreamEvent $event): bool => $event instanceof StepFinishEvent))[0] ?? null;
}

dataset('providers that stream tools', ['openai', 'openai chat', 'anthropic', 'azure', 'deepseek', 'gemini', 'groq', 'mistral', 'ollama', 'openrouter', 'qwen', 'requesty', 'vertex', 'xai', 'z']);

/** The providers that get the reasoning of an earlier step with calls back. */
dataset('providers that read their reasoning again', ['openai', 'anthropic', 'deepseek', 'gemini', 'openrouter', 'vertex']);

it('says that a step which waits ended with tool calls', function (string $provider, bool $client): void {
    $bodies = [];
    $tool = $client ? Tool::as('pay')->for('t')->withStringParameter('to', 't')->clientExecuted() : pausedTool()->requiresApproval();
    $events = pausedStream($provider, $tool, [new UserMessage('pay Bob')], [true], $bodies);

    expect($bodies)->toHaveCount(1)
        ->and(pausedFirstStep($events)?->finishReason)->toBe(FinishReason::ToolCalls)
        ->and(end($events))->toBeInstanceOf(StreamEndEvent::class)
        ->and(end($events)->finishReason)->toBe(FinishReason::ToolCalls);
})->with('providers that stream tools')->with(['an approval' => [false], 'the client' => [true]]);

it('sends the reasoning of a step that waited when its conversation goes on from the stream', function (string $provider): void {
    $bodies = [];
    $asked = new UserMessage('pay Bob');
    $tool = pausedTool()->requiresApproval();
    $messages = StreamedMessages::fromEvents(pausedStream($provider, $tool, [$asked], [true], $bodies))->all();
    $waiting = $messages[0];
    expect($messages)->toHaveCount(1)
        ->and($waiting)->toBeInstanceOf(AssistantMessage::class)
        ->and($waiting->toolApprovalRequests)->toHaveCount(1);

    $answer = new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($waiting->toolApprovalRequests[0]->approvalId, true)]);
    pausedStream($provider, $tool, [$asked, $waiting, $answer], [false], $bodies);

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('PAID_Bob')
        ->and(substr_count($bodies[0], PAUSED_REASONING))->toBe(1);
})->with('providers that read their reasoning again');

it('sends the reasoning of a finished step when its conversation goes on from the stream', function (string $provider): void {
    $bodies = [];
    $asked = new UserMessage('pay Bob');
    $events = pausedStream($provider, pausedTool(), [$asked], [true, false], $bodies);
    $inTheRun = $bodies[1];
    expect($bodies)->toHaveCount(2)
        ->and(substr_count($inTheRun, PAUSED_REASONING))->toBe(1);

    pausedStream($provider, pausedTool(), [$asked, ...StreamedMessages::fromEvents($events)->all(), new UserMessage('thanks')], [false], $bodies);

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('PAID_Bob')
        ->and(substr_count($bodies[0], PAUSED_REASONING))->toBe(1);
})->with('providers that read their reasoning again');

it('carries the id of the OpenAI response at the end of a stream that waits', function (bool $client): void {
    $bodies = [];
    $tool = $client ? Tool::as('pay')->for('t')->withStringParameter('to', 't')->clientExecuted() : pausedTool()->requiresApproval();
    $waiting = pausedStream('openai', $tool, [new UserMessage('pay Bob')], [true], $bodies);
    $finished = pausedStream('openai', pausedTool(), [new UserMessage('pay Bob')], [true, false], $bodies);

    expect(end($waiting)->additionalContent['response_id'] ?? null)->toBe('resp_1')
        ->and(end($finished)->additionalContent['response_id'] ?? null)->toBe('resp_1');
})->with(['an approval' => [false], 'the client' => [true]]);

it('carries no id at the end of a stream that waits when the reply holds none', function (): void {
    $bodies = [];
    $events = pausedStream('openai chat', pausedTool()->requiresApproval(), [new UserMessage('pay Bob')], [true], $bodies);

    expect(end($events)->additionalContent)->toBe([]);
});
