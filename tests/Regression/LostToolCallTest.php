<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\PrismServer;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;

// A reply with a call that does not run, and that does not say why with a
// finish reason of its own, is an error. The call never runs.

beforeEach(function (): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.openai.api_key', 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    $this->ran = 0;
});

/** @return array<string, mixed> */
function lostGeminiReply(?string $reason, bool $call): array
{
    return [
        'candidates' => [array_filter([
            'content' => ['role' => 'model', 'parts' => [$call ? ['functionCall' => ['name' => 'look', 'args' => (object) []]] : ['text' => '{"a":"b"}']]],
            'finishReason' => $reason,
        ])],
        'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 2, 'totalTokenCount' => 5],
        'modelVersion' => 'm',
    ];
}

/** @return array<string, mixed> */
function lostSteeredReply(bool $call): array
{
    return [
        'id' => 'resp_1', 'object' => 'response', 'model' => 'm', 'status' => 'incomplete', 'incomplete_details' => ['reason' => 'steered'],
        'output' => [$call
            ? ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'look', 'arguments' => '{}', 'status' => 'completed']
            : ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'so far', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2, 'total_tokens' => 5],
    ];
}

/** @param list<array<string, mixed>> $events */
function lostStreamBody(array $events): string
{
    return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", $events));
}

/** @param list<array<string, mixed>> $replies each the reply to one request */
function lostFake(string $kind, array $replies): void
{
    $sequence = Http::fakeSequence();

    foreach ($replies as $reply) {
        $kind === 'stream'
            ? $sequence->push(lostStreamBody([$reply]), 200, ['Content-Type' => 'text/event-stream'])
            : $sequence->push($reply);
    }
}

/** Asks with a tool that counts its calls. @return Throwable|FinishReason what is thrown, or how it ended */
function lostAsk(string $provider, string $kind): Throwable|FinishReason
{
    $tool = (new Tool)->as('look')->for('Looks')->using(function (): string {
        test()->ran++;

        return 'seen';
    });

    try {
        if ($kind === 'structured') {
            return Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('o', 'd', [new StringSchema('a', 'b')], ['a']))
                ->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asStructured()->finishReason;
        }

        $request = Prism::text()->using($provider, 'm')->withPrompt('go')->withTools([$tool])->withMaxSteps(2);

        if ($kind === 'text') {
            return $request->asText()->finishReason;
        }

        $events = iterator_to_array($request->asStream(), false);

        return end($events)->finishReason;
    } catch (Throwable $error) {
        return $error;
    }
}

function lostExpectError(mixed $end, string $kind, string $text): void
{
    expect($end)->toBeInstanceOf($kind === 'stream' ? PrismStreamDecodeException::class : PrismException::class)
        ->and($end->getMessage())->toContain($text)
        ->and(test()->ran)->toBe(0);
    Http::assertSentCount(1);

    if ($kind === 'stream') {
        expect($end->streamFailureUsage())->not->toBeNull();
    }
}

it('is an error when a reply holds a call and ends for another reason', function (string $provider, string $kind, ?string $reason, string $text): void {
    lostFake($kind, [lostGeminiReply($reason, true)]);

    lostExpectError(lostAsk($provider, $kind), $kind, "the reply holds a function call but {$text}, so none of its calls ran");
})->with(['gemini', 'vertex'])->with(['text', 'structured', 'stream'])->with([
    'language' => ['LANGUAGE', 'ended as "LANGUAGE"'],
    'other' => ['OTHER', 'ended as "OTHER"'],
    'a word of another form' => ['<b>new</b>', 'ended for an unknown reason'],
]);

it('is an error when a reply holds a call and gives no reason', function (string $provider, string $kind): void {
    lostFake($kind, [lostGeminiReply(null, true)]);

    lostExpectError(lostAsk($provider, $kind), $kind, 'the reply holds a function call but gives no finish reason, so none of its calls ran');
})->with([
    'gemini, text' => ['gemini', 'text'],
    'gemini, structured' => ['gemini', 'structured'],
    'gemini, stream' => ['gemini', 'stream'],
    'vertex, text' => ['vertex', 'text'],
    'vertex, structured' => ['vertex', 'structured'],
]);

it('is an error when the reason says that a call was lost', function (string $provider, string $kind, string $reason): void {
    lostFake($kind, [lostGeminiReply($reason, false)]);

    lostExpectError(lostAsk($provider, $kind), $kind, "the reply ended as \"{$reason}\", so a call of the model did not run");
})->with(['gemini', 'vertex'])->with(['text', 'structured', 'stream'])->with(['UNEXPECTED_TOOL_CALL', 'TOO_MANY_TOOL_CALLS']);

it('runs the call when the reply ends normally', function (string $provider, string $kind): void {
    lostFake($kind, [lostGeminiReply('STOP', true), lostGeminiReply('STOP', false)]);

    expect(lostAsk($provider, $kind))->toBe(FinishReason::Stop)
        ->and($this->ran)->toBe(1);
})->with(['gemini', 'vertex'])->with(['text', 'structured', 'stream']);

it('keeps the finish reason of a reply that says why it ended', function (string $kind, string $reason, bool $call, FinishReason $expected): void {
    lostFake($kind, [lostGeminiReply($reason, $call)]);

    expect(lostAsk('gemini', $kind))->toBe($expected)
        ->and($this->ran)->toBe(0);
})->with(['text', 'stream'])->with([
    'cut off, with a call' => ['MAX_TOKENS', true, FinishReason::Length],
    'filtered, with a call' => ['SAFETY', true, FinishReason::ContentFilter],
    'an invalid call' => ['MALFORMED_FUNCTION_CALL', false, FinishReason::ContentFilter],
    'another reason, without a call' => ['LANGUAGE', false, FinishReason::Other],
]);

it('is an error when an openai response was steered away from its calls', function (string $kind): void {
    if ($kind === 'stream') {
        $item = lostSteeredReply(true)['output'][0];
        Http::fakeSequence()->push(lostStreamBody([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm', 'status' => 'in_progress']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'arguments' => '', 'status' => 'in_progress']],
            ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.incomplete', 'response' => lostSteeredReply(true)],
        ]), 200, ['Content-Type' => 'text/event-stream']);
    } else {
        lostFake($kind, [lostSteeredReply(true)]);
    }

    lostExpectError(lostAsk('openai', $kind), $kind, 'the response was steered to another request before its calls could run, so none of them ran');
})->with(['text', 'structured', 'stream']);

it('keeps an openai response that was steered without a call', function (): void {
    lostFake('text', [lostSteeredReply(false)]);

    expect(lostAsk('openai', 'text'))->toBe(FinishReason::Other);
});

it('answers a reply with a lost call as an error in the server', function (bool $stream): void {
    Exceptions::fake();
    lostFake($stream ? 'stream' : 'text', [lostGeminiReply('LANGUAGE', true)]);
    PrismServer::register('m', fn () => Prism::text()->using('gemini', 'm')->withTools([
        (new Tool)->as('look')->for('Looks')->using(function (): string {
            $this->ran++;

            return 'seen';
        }),
    ]));

    $response = $this->postJson('prism/openai/v1/chat/completions', ['model' => 'm', 'stream' => $stream, 'messages' => [['role' => 'user', 'content' => 'go']]]);
    $output = $stream ? (string) $response->streamedContent() : (string) $response->getContent();

    expect($response->getStatusCode())->toBe($stream ? 200 : 500)
        ->and(substr_count($output, 'The server could not complete the request.'))->toBe(1)
        ->and($output)->not->toContain('"finish_reason":"stop"')
        ->and($this->ran)->toBe(0);
    Exceptions::assertReportedCount(1);
})->with(['one reply' => false, 'stream' => true]);
