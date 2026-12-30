<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming\Adapters;

use Generator;
use Illuminate\Support\Collection;
use Prism\Prism\Streaming\Adapters\Concerns\AnswersFailures;
use Prism\Prism\Streaming\Adapters\Concerns\HandlesClientDisconnects;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Support\FailureReport;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\Text\PendingRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SSEAdapter
{
    use AnswersFailures;
    use HandlesClientDisconnects;

    /**
     * @param  callable(PendingRequest, Collection<int, StreamEvent>): void|null  $callback
     */
    public function __invoke(Generator $events, ?PendingRequest $pendingRequest = null, ?callable $callback = null): StreamedResponse
    {
        return response()->stream(function () use ($events, $pendingRequest, $callback): void {
            try {
                /** @var Collection<int, StreamEvent> $collectedEvents */
                $collectedEvents = new Collection;

                try {
                    foreach ($events as $event) {
                        $collectedEvents->push($event);

                        if ($this->connectionAborted()) {
                            $this->collectRanToolStep($events, $collectedEvents);

                            break;
                        }

                        $this->output($event);
                    }
                } catch (Throwable $e) {
                    // The app gets the exception itself. The client gets a fixed text, never the exception's own.
                    FailureReport::send($e);

                    $answer = $this->answerFailure($e, $collectedEvents);

                    if ($answer instanceof ErrorEvent) {
                        $this->output($answer);
                    }
                }

                if ($callback !== null && $pendingRequest instanceof PendingRequest) {
                    $callback($pendingRequest, $collectedEvents);
                }
            } catch (Throwable $error) {
                throw TraceArguments::remove($error);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    protected function output(StreamEvent $event): void
    {
        echo vsprintf("event: %s\ndata: %s\n\n", [
            $event->type()->value,
            json_encode($event->toArray()),
        ]);

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
