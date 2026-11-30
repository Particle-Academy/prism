<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The total wall-clock deadline of one streamed request: from the moment the
 * request is sent to the moment its body has been read to the end.
 *
 * The HTTP client's `timeout` means a total limit for an ordinary request, but
 * Guzzle's stream handler applies it to each read of a streamed body instead,
 * so a reply that keeps arriving (text deltas, or keep-alive pings a handler
 * drops without yielding) was never bounded at all. This restores the total
 * meaning for streamed bodies:
 *
 * - by default the deadline is the request's `timeout` client option, which is
 *   `prism.request_timeout` unless a provider or `withClientOptions()` sets it;
 * - the `stream_deadline` client option sets it explicitly, in seconds;
 *   `0` turns the total deadline off and leaves only the per-read timeout;
 * - a `timeout` of `0` (no limit) means no total deadline either.
 *
 * Every read of the body checks it, before and after the read, so lines a
 * handler drops are checked as well. Past the deadline the body is closed and
 * PrismStreamDeadlineExceededException is thrown; nothing read after the
 * deadline is returned.
 */
class StreamDeadline
{
    /** The client option that sets the deadline explicitly, in seconds. */
    public const OPTION = 'stream_deadline';

    private static ?Closure $clock = null;

    protected function __construct(
        public readonly float $seconds,
        private readonly float $startedAt,
    ) {}

    /**
     * HTTP client middleware: bounds the body of every streamed response
     * (`stream => true`) by its deadline. Other requests pass through.
     */
    public static function middleware(): callable
    {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
            // Started before the request is sent, so the wait for the
            // response headers counts towards the deadline too.
            $deadline = empty($options['stream']) ? null : self::fromOptions($options);

            if (! $deadline instanceof self) {
                return $handler($request, $options);
            }

            return $handler($request, $options)->then(
                static fn (ResponseInterface $response): ResponseInterface => $response->withBody(new DeadlineStream($response->getBody(), $deadline))
            );
        };
    }

    /**
     * Start a deadline for a request with these client options, or null when
     * the options set no total deadline.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function fromOptions(array $options): ?self
    {
        $seconds = self::secondsFrom($options);

        return $seconds === null ? null : new self($seconds, self::now());
    }

    /**
     * The deadline these client options set, in seconds; null for none.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function secondsFrom(array $options): ?float
    {
        if (array_key_exists(self::OPTION, $options) && $options[self::OPTION] !== null) {
            $value = $options[self::OPTION];

            if (is_bool($value) || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
                throw new PrismException('The stream_deadline client option must be a finite number of seconds, zero or greater; zero turns the total stream deadline off.');
            }

            return (float) $value > 0 ? (float) $value : null;
        }

        $timeout = $options['timeout'] ?? null;

        if (is_bool($timeout) || ! is_numeric($timeout) || ! is_finite((float) $timeout) || (float) $timeout <= 0) {
            return null;
        }

        return (float) $timeout;
    }

    public function elapsed(): float
    {
        return max(0.0, self::now() - $this->startedAt);
    }

    /**
     * Throw once the deadline has passed, after calling $close to release the
     * underlying stream.
     *
     * @param  (Closure(): mixed)|null  $close
     */
    public function enforce(?Closure $close = null): void
    {
        $elapsed = $this->elapsed();

        if ($elapsed <= $this->seconds) {
            return;
        }

        if ($close instanceof Closure) {
            $close();
        }

        throw new PrismStreamDeadlineExceededException($this->seconds, $elapsed);
    }

    /**
     * Replace the monotonic clock (seconds as a float). Pass null to restore
     * the real clock. A test seam; production code never calls it.
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function useClock(?Closure $clock): void
    {
        self::$clock = $clock;
    }

    public static function now(): float
    {
        return self::$clock instanceof Closure ? (float) (self::$clock)() : hrtime(true) / 1_000_000_000;
    }
}
