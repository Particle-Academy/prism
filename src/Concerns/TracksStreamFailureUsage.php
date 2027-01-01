<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Generator;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\SilentStream;
use Prism\Prism\Streaming\StreamFailureUsageTracker;
use Prism\Prism\Support\StreamReadFailure;
use Prism\Prism\ValueObjects\StreamFailureUsage;
use Psr\Http\Message\StreamInterface;
use Throwable;

trait TracksStreamFailureUsage
{
    protected ?StreamFailureUsageTracker $streamFailureTracker = null;

    /** Whether the last read failed after the calls of the reply were complete. */
    protected bool $streamBrokeOff = false;

    protected function streamFailureUsage(): ?StreamFailureUsage
    {
        return $this->streamFailureTracker?->snapshot();
    }

    /**
     * For reading what a chunk holds: a refusal carries the usage the stream
     * has reported so far.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    protected function readWithFailureUsage(Closure $read): mixed
    {
        try {
            return $read();
        } catch (PrismException $exception) {
            throw $exception->withStreamFailureUsage($this->streamFailureUsage());
        }
    }

    /**
     * The catch surrounds the native body read/decoder only. Consumer, listener
     * and tool code runs outside it and keeps its own exception semantics.
     *
     * With `$callsComplete` the reply has ended with its calls and only usage
     * can follow, so a stream that breaks off there ends: the read gives null.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return ($callsComplete is true ? Generator<int, ErrorEvent, mixed, T|null> : Generator<int, ErrorEvent, mixed, T>)
     */
    protected function readStreamValue(Closure $read, bool $callsComplete = false): Generator
    {
        $this->streamBrokeOff = false;

        try {
            $data = $read();
        } catch (Throwable $exception) {
            if ($callsComplete && StreamReadFailure::is($exception)) {
                $this->streamBrokeOff = true;

                return null;
            }

            if ($exception instanceof PrismException) {
                $exception->withStreamFailureUsage($this->streamFailureUsage());
            } elseif ($this->streamFailureUsage() !== null) {
                yield new ErrorEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    errorType: 'stream_read_failed',
                    message: 'The provider stream could not be read.',
                    recoverable: false,
                    failureUsage: $this->streamFailureUsage(),
                );
            }

            throw $exception;
        }

        if (is_array($data)) {
            $this->streamFailureTracker?->record($data);
        }

        return $data;
    }

    /** The body to read from: once the calls are complete, one that is silent for a whole read timeout has ended. */
    protected function streamBody(StreamInterface $body, bool $callsComplete): StreamInterface
    {
        return $callsComplete ? new SilentStream($body) : $body;
    }
}
