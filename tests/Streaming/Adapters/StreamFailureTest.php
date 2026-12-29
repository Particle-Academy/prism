<?php

declare(strict_types=1);

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Prism\Prism\Events\Broadcasting\ErrorBroadcast;
use Prism\Prism\Events\Broadcasting\TextDeltaBroadcast;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Adapters\BroadcastAdapter;
use Prism\Prism\Streaming\Adapters\DataProtocolAdapter;
use Prism\Prism\Streaming\Adapters\SSEAdapter;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Text\PendingRequest;
use Prism\Prism\ValueObjects\StreamFailureUsage;
use Prism\Prism\ValueObjects\Usage;

// An exception in the middle of a stream, sent as an event stream or broadcast.

class StreamFailureOfTest extends PrismException
{
    public function __construct(string $message = 'private words')
    {
        parent::__construct($message, 7654321);
        $this->file = '/srv/private-place/File.php';
        $this->line = 1234567;
    }
}

/** @param  list<StreamEvent>  $more */
function streamFailureEvents(Throwable $e, array $more = []): Generator
{
    yield new TextDeltaEvent('evt_1', 1, 'Hello', 'msg_1');
    yield from $more;

    throw $e;
}

/** What the client reads of an event stream. */
function streamFailureBody(Generator $events, ?callable $callback = null): string
{
    $body = '';
    $level = ob_get_level();
    ob_start(function (string $bytes) use (&$body): string {
        $body .= $bytes;

        return '';
    });

    try {
        (new SSEAdapter)($events, Prism::text(), $callback)->sendContent();
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    return $body;
}

/** @return list<array<string, mixed>> the error events of an event stream */
function streamFailureErrors(string $body): array
{
    preg_match_all('/^event: error\ndata: (.+)$/m', $body, $found);

    return array_map(fn (string $data): array => json_decode($data, true, 512, JSON_THROW_ON_ERROR), $found[1]);
}

function streamFailureUsage(): StreamFailureUsage
{
    return new StreamFailureUsage(new Usage(3, 2), 0, ['prompt_tokens', 'completion_tokens']);
}

dataset('usage of the failed stream', ['none' => [false], 'some' => [true]]);

it('answers an exception in an event stream with a fixed error event and reports it once', function (bool $counted): void {
    Exceptions::fake();
    $usage = $counted ? streamFailureUsage() : null;
    $e = (new StreamFailureOfTest)->withStreamFailureUsage($usage);
    $body = streamFailureBody(streamFailureEvents($e));
    $errors = streamFailureErrors($body);

    expect($body)->toContain('"delta":"Hello"')
        ->and($errors)->toHaveCount(1)
        ->and(array_diff_key($errors[0], ['id' => 0, 'timestamp' => 0]))->toBe([
            'error_type' => 'stream_failed',
            'message' => 'An error occurred while generating the response.',
            'recoverable' => false,
            'metadata' => null,
            ...($usage instanceof StreamFailureUsage ? ['failure_usage' => json_decode((string) json_encode($usage), true)] : []),
        ]);
    Exceptions::assertReported(StreamFailureOfTest::class);
    Exceptions::assertReportedCount(1);
})->with('usage of the failed stream');

it('tells the client of an event stream nothing about the exception', function (string $part): void {
    Exceptions::fake();

    expect(streamFailureBody(streamFailureEvents(new StreamFailureOfTest)))->not->toContain($part);
})->with(['class' => ['StreamFailureOfTest'], 'message' => ['private words'], 'file' => ['private-place'], 'line' => ['1234567'], 'code' => ['7654321']]);

it('gives the callback of an event stream the whole error', function (): void {
    Exceptions::fake();
    $received = [];
    streamFailureBody(streamFailureEvents(new StreamFailureOfTest), function (PendingRequest $request, Collection $events) use (&$received): void {
        $received[] = $events;
    });

    expect($received)->toHaveCount(1)
        ->and($received[0])->toHaveCount(2)
        ->and($received[0]->last())->toBeInstanceOf(ErrorEvent::class)
        ->and($received[0]->last()->errorType)->toBe(StreamFailureOfTest::class)
        ->and($received[0]->last()->message)->toBe('private words')
        ->and($received[0]->last()->metadata)->toBe(['code' => 7654321, 'file' => '/srv/private-place/File.php', 'line' => 1234567]);
});

it('sends no second error event after one that says that the stream could not be read', function (): void {
    Exceptions::fake();
    $told = new ErrorEvent('evt_2', 2, 'stream_read_failed', 'The provider stream could not be read.', false, failureUsage: streamFailureUsage());
    $errors = streamFailureErrors(streamFailureBody(streamFailureEvents(new StreamFailureOfTest, [$told])));

    expect(array_column($errors, 'error_type'))->toBe(['stream_read_failed']);
    Exceptions::assertReportedCount(1);
});

it('broadcasts a fixed error event, then throws the exception on without reporting it', function (bool $counted): void {
    Exceptions::fake();
    Event::fake([TextDeltaBroadcast::class, ErrorBroadcast::class]);
    $usage = $counted ? streamFailureUsage() : null;
    $e = (new StreamFailureOfTest)->withStreamFailureUsage($usage);
    $received = [];
    $thrown = null;

    try {
        (new BroadcastAdapter(new Channel('c')))(streamFailureEvents($e), Prism::text(), function (PendingRequest $request, Collection $events) use (&$received): void {
            $received[] = $events->last();
        });
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    $sent = Event::dispatched(ErrorBroadcast::class)->map(fn (array $arguments): array => $arguments[0]->broadcastWith())->values()->all();

    expect($thrown)->toBe($e)
        ->and($sent)->toHaveCount(1)
        ->and(array_diff_key($sent[0], ['id' => 0, 'timestamp' => 0]))->toBe([
            'error_type' => 'stream_failed',
            'message' => 'An error occurred while generating the response.',
            'recoverable' => false,
            'metadata' => null,
            ...($usage instanceof StreamFailureUsage ? ['failure_usage' => $usage->toArray()] : []),
        ])
        ->and($received)->toHaveCount(1)
        ->and($received[0]->errorType)->toBe(StreamFailureOfTest::class)
        ->and($received[0]->message)->toBe('private words');
    Event::assertDispatchedTimes(TextDeltaBroadcast::class, 1);
    Exceptions::assertNothingReported();
})->with('usage of the failed stream');

it('throws the first exception on when the error event and the callback fail too, and reports those', function (): void {
    Exceptions::fake();
    config()->set('broadcasting.default', 'null');
    Event::listen(ErrorBroadcast::class, fn () => throw new RuntimeException('second'));
    $e = new StreamFailureOfTest('first');
    $thrown = null;

    try {
        (new BroadcastAdapter(new Channel('c')))(streamFailureEvents($e), Prism::text(), fn () => throw new LogicException('third'));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBe($e);
    Exceptions::assertReported(RuntimeException::class);
    Exceptions::assertReported(LogicException::class);
    Exceptions::assertNotReported(StreamFailureOfTest::class);
    Exceptions::assertReportedCount(2);
});

/** The error handler of an app whose log is gone. */
function streamFailureUnreported(int $times): void
{
    $handler = Mockery::mock(ExceptionHandler::class);
    $handler->shouldReceive('report')->times($times)->andThrow(new RuntimeException('log is gone'));
    app()->instance(ExceptionHandler::class, $handler);
}

it('ends an event stream with its error event and callback even when reporting fails', function (): void {
    streamFailureUnreported(1);
    $received = 0;
    $body = streamFailureBody(streamFailureEvents(new StreamFailureOfTest), function () use (&$received): void {
        $received++;
    });

    expect(array_column(streamFailureErrors($body), 'error_type'))->toBe(['stream_failed'])
        ->and($body)->not->toContain('log is gone')
        ->and($received)->toBe(1);
});

it('ends a data stream with its error and end mark even when reporting fails', function (): void {
    streamFailureUnreported(1);
    $received = 0;
    $body = '';
    ob_start(function (string $bytes) use (&$body): string {
        $body .= $bytes;

        return '';
    });

    try {
        (new DataProtocolAdapter)(streamFailureEvents(new StreamFailureOfTest), Prism::text(), function () use (&$received): void {
            $received++;
        })->sendContent();
    } finally {
        ob_end_clean();
    }

    expect($body)->toContain('"errorText":"An error occurred while generating the response."')
        ->and($body)->not->toContain('log is gone')
        ->and($body)->toEndWith("data: [DONE]\n\n")
        ->and($received)->toBe(1);
});

it('throws the first exception of a broadcast on even when reporting a second one fails', function (): void {
    Event::fake([TextDeltaBroadcast::class, ErrorBroadcast::class]);
    streamFailureUnreported(1);
    $e = new StreamFailureOfTest('first');
    $thrown = null;

    try {
        (new BroadcastAdapter(new Channel('c')))(streamFailureEvents($e), Prism::text(), fn () => throw new LogicException('second'));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBe($e);
});
