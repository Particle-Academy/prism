<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Generator;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\StreamedChoice;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Support\BodyError;
use Prism\Prism\Support\LostToolCall;

/**
 * For a stream handler with TracksStreamFailureUsage whose provider reports a
 * failure after the reply has started as an error in the stream. It ends the
 * reply: of what comes after it only usage counts, and no tool call of it runs.
 */
trait ReportsStreamErrors
{
    /**
     * @param  mixed  $error  what the chunk holds as its error; one whose values are all empty is none
     *
     * @throws PrismRateLimitedException
     */
    protected function streamErrorEvent(mixed $error): ?ErrorEvent
    {
        if (! BodyError::holds($error)) {
            return null;
        }

        $read = static function (string ...$keys) use ($error): ?string {
            foreach ($keys as $key) {
                $value = data_get($error, $key);

                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }

            return null;
        };
        $type = $read('type', 'status', 'code') ?? 'unknown_error';

        if ($type === 'rate_limit_exceeded' || $read('code') === '429') {
            throw (new PrismRateLimitedException([]))->withStreamFailureUsage($this->streamFailureUsage());
        }

        return new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: $type,
            message: $read('message') ?? BodyError::text(data_get($error, 'message')) ?? BodyError::text($error) ?? 'No error message provided',
            recoverable: false,
            failureUsage: $this->streamFailureUsage(),
        );
    }

    /**
     * For a stream that ended without the server saying why the reply ended:
     * a dropped connection, or a proxy cutting it short.
     */
    protected function incompleteStreamEvent(string $provider): ErrorEvent
    {
        return new ErrorEvent(
            id: EventID::generate(),
            timestamp: time(),
            errorType: 'incomplete_stream',
            message: "The stream ended before {$provider} finished the message.",
            recoverable: false,
            failureUsage: $this->streamFailureUsage(),
        );
    }

    /**
     * A decoded Chat Completions chunk with its first choice alone, see
     * StreamedChoice. The step remembers whether the first choice ever came.
     *
     * @return array<string, mixed>|null
     */
    protected function firstChoice(mixed $chunk, string $provider, string $holds = 'delta'): ?array
    {
        $read = StreamedChoice::first($chunk, $provider, $holds);

        if (BodyError::givesNoReason($chunk)) {
            $this->state->noteUnexplainedError();
        }

        if (is_array($chunk) && ! in_array($chunk['choices'] ?? null, [null, '', []], true)) {
            $this->state->noteChoices(($read['choices'] ?? []) !== []);
        }

        if (LostToolCall::isUnread(data_get($read, "choices.0.{$holds}"))) {
            $this->state->noteUnreadCall();
        }

        return $read;
    }

    /**
     * The end of a reply whose stream gave no finish reason. Only the end mark
     * of the provider says that the reply is whole, and it says nothing about a
     * call: one that stands without a finish reason may be cut off. The same is
     * so when only choices with another index came, as the reply Prism reads
     * never did, and when an error without a reason is all that came. That is
     * reported and the step ends in an error.
     *
     * @return Generator<int, ErrorEvent, mixed, FinishReason>
     */
    protected function endWithoutReason(string $provider, bool $holdsCall): Generator
    {
        if ($this->state->hasEndMark() && ! $holdsCall && ! $this->state->holdsOnlyOtherChoices() && ! $this->state->holdsOnlyAnError()) {
            return FinishReason::Stop;
        }

        $this->state->withFinishReason(FinishReason::Error);

        yield $this->incompleteStreamEvent($provider);

        return FinishReason::Error;
    }

    /**
     * A stream that holds a call and ended for a reason Prism does not know
     * fails: none of its calls ran.
     *
     * @param  mixed  $reason  the finish reason as the provider wrote it
     *
     * @throws PrismStreamDecodeException
     */
    protected function refuseLostCall(string $provider, mixed $reason, FinishReason $finishReason, bool $holdsCall): void
    {
        $lost = LostToolCall::text($reason, $finishReason, $holdsCall)
            ?? LostToolCall::unreadText($finishReason, $holdsCall, $this->state->holdsUnreadCall());

        if ($lost !== null) {
            throw (new PrismStreamDecodeException($provider, reason: $lost))->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * Closes the text or the thinking a failed reply left open, so every start
     * has its complete.
     *
     * @return Generator<TextCompleteEvent|ThinkingCompleteEvent>
     */
    protected function completeFailedBlocks(StreamState $state, bool $thinkingOpen = false): Generator
    {
        if ($thinkingOpen) {
            yield new ThinkingCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $state->reasoningId()
            );
        }

        if ($state->hasTextStarted()) {
            $state->markTextCompleted();

            yield new TextCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $state->messageId()
            );
        }
    }
}
