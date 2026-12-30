<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming\Adapters\Concerns;

use Illuminate\Support\Collection;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Throwable;

trait AnswersFailures
{
    /**
     * Adds the error to the events the callback gets and returns the event for
     * the client, which holds nothing of the exception but its usage. Null when
     * the client already got an event for it.
     *
     * @param  Collection<int, StreamEvent>  $collectedEvents
     */
    protected function answerFailure(Throwable $e, Collection $collectedEvents): ?ErrorEvent
    {
        $last = $collectedEvents->last();

        if ($last instanceof ErrorEvent && $last->errorType === 'stream_read_failed') {
            return null;
        }

        $id = EventID::generate();
        $time = time();
        $usage = $e instanceof PrismException ? $e->streamFailureUsage() : null;

        $collectedEvents->push(new ErrorEvent(
            id: $id,
            timestamp: $time,
            errorType: $e::class,
            message: $e->getMessage(),
            recoverable: false,
            metadata: ['code' => $e->getCode(), 'file' => $e->getFile(), 'line' => $e->getLine()],
            failureUsage: $usage,
        ));

        return new ErrorEvent(
            id: $id,
            timestamp: $time,
            errorType: 'stream_failed',
            message: 'An error occurred while generating the response.',
            recoverable: false,
            failureUsage: $usage,
        );
    }
}
