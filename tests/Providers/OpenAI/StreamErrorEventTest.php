<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ErrorEvent;

/*
 * The Responses API writes the fields of an error into the `error` event
 * itself; some servers put them under `error`. Both are read.
 */

/** @param  array<string, mixed>  $event */
function streamErrorEventSend(array $event): array
{
    config()->set('prism.providers.openai.api_key', 'k');
    Http::fake(['*' => Http::response('data: '.json_encode(['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'm']])."\n\ndata: ".json_encode($event)."\n\n")])->preventStrayRequests();

    return iterator_to_array(Prism::text()->using('openai', 'm')->withPrompt('go')->asStream(), false);
}

it('names the error of an error event in both shapes', function (array $event, string $code, string $message): void {
    $thrown = null;

    try {
        streamErrorEventSend(['type' => 'error', 'sequence_number' => 3, ...$event]);
    } catch (PrismException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeInstanceOf(PrismRateLimitedException::class)
        ->and($thrown?->getMessage())->toBe("Sending to model m failed. Code: {$code}. Message: {$message}");
})->with([
    'in the event' => [['code' => 'server_error', 'message' => 'THE_REASON', 'param' => null], 'server_error', 'THE_REASON'],
    'in the event, no code' => [['code' => null, 'message' => 'THE_REASON', 'param' => 'input'], 'unknown_error', 'THE_REASON'],
    'in the event, no message' => [['code' => 'server_error', 'message' => '', 'param' => null], 'server_error', 'No error message provided'],
    'in the event, beside an empty error' => [['code' => 'server_error', 'message' => 'THE_REASON', 'error' => ['code' => null, 'message' => null]], 'server_error', 'THE_REASON'],
    'under error' => [['error' => ['code' => 'server_error', 'message' => 'THE_REASON']], 'server_error', 'THE_REASON'],
    'under error, a text' => [['error' => 'THE_REASON'], 'unknown_error', 'THE_REASON'],
    'nothing' => [[], 'unknown_error', 'No error message provided'],
]);

it('throws the rate limit of a stream as one in every shape', function (array $event): void {
    expect(fn (): array => streamErrorEventSend($event))->toThrow(PrismRateLimitedException::class);
})->with([
    'in the event' => [['type' => 'error', 'code' => 'rate_limit_exceeded', 'message' => 'Slow down', 'param' => null, 'sequence_number' => 1]],
    'under error' => [['type' => 'error', 'error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down']]],
    'under error, as its type' => [['type' => 'error', 'error' => ['type' => 'rate_limit_exceeded', 'code' => null, 'message' => 'Slow down']]],
    'a failed response' => [['type' => 'response.failed', 'response' => ['id' => 'resp_1', 'status' => 'failed', 'output' => [], 'error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down']]]],
]);

it('tells every other reason of a failed response', function (): void {
    $events = streamErrorEventSend(['type' => 'response.failed', 'response' => ['id' => 'resp_1', 'status' => 'failed', 'output' => [], 'error' => ['code' => 'server_error', 'message' => 'THE_REASON']]]);
    $error = collect($events)->whereInstanceOf(ErrorEvent::class)->sole();

    expect([$error->errorType, $error->message])->toBe(['server_error', 'THE_REASON']);
});
