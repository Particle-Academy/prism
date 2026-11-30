<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;
use LogicException;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The total wall-clock deadline of one streamed request: from the moment the
 * request is sent to the moment its body has been read to the end.
 *
 * Guzzle's stream handler applies the client `timeout` to each read of a
 * streamed body rather than to the whole request, so a reply that keeps
 * arriving (text deltas, or keep-alive pings a handler drops without yielding)
 * was never bounded at all. The deadline is:
 *
 * - the `stream_deadline` client option, in seconds, when a request sets it;
 * - otherwise the `prism.stream_deadline` config value (env
 *   `PRISM_STREAM_DEADLINE`), 300 seconds by default; an empty value is
 *   unset;
 * - `0` in either place turns the total deadline off.
 *
 * Every read of the body checks it, before and after the read, so lines a
 * handler drops are checked as well. Past the deadline the body is closed and
 * PrismStreamDeadlineExceededException is thrown; nothing read after the
 * deadline is returned.
 *
 * The checks run when a read returns, so a connection that sends nothing at
 * all is bounded by the client's own limits instead: `timeout` for connecting
 * and the wait for the response headers, `read_timeout` for each read of the
 * body (on Guzzle 7 `timeout` also limits each read). The middleware lowers
 * both to the deadline when they are longer, zero or unset, so a silent
 * connection ends within at most twice the deadline.
 */
class StreamDeadline
{
    /** The client option that sets the deadline explicitly, in seconds. */
    public const OPTION = 'stream_deadline';

    /** The deadline when neither the request nor the config sets one. */
    public const DEFAULT_SECONDS = 300;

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
            // Started before the request is sent, so the time to the response
            // headers counts towards the deadline.
            $deadline = empty($options['stream']) ? null : self::fromOptions($options);

            if (! $deadline instanceof self) {
                return $handler($request, $options);
            }

            return $handler($request, self::boundReadTimeouts($options, $deadline->seconds))->then(
                static fn (ResponseInterface $response): ResponseInterface => $response->withBody(new DeadlineStream($response->getBody(), $deadline))
            );
        };
    }

    /**
     * Start a deadline for a request with these client options, or null when
     * the deadline is turned off.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function fromOptions(array $options): ?self
    {
        $seconds = self::secondsFrom($options);

        return $seconds === null ? null : new self($seconds, self::now());
    }

    /**
     * The deadline for a request with these client options, in seconds; null
     * when it is turned off.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function secondsFrom(array $options): ?float
    {
        if (array_key_exists(self::OPTION, $options) && $options[self::OPTION] !== null) {
            return self::validSeconds($options[self::OPTION], 'The stream_deadline client option');
        }

        $configured = function_exists('config') ? config('prism.stream_deadline') : null;

        // An empty PRISM_STREAM_DEADLINE is unset, not invalid.
        if ($configured === null || $configured === '') {
            $configured = self::DEFAULT_SECONDS;
        }

        return self::validSeconds($configured, 'The prism.stream_deadline config value');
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
     * Replace the monotonic clock (seconds as a float) in the package's own
     * tests. Refused outside unit tests; null restores the real clock.
     *
     * @internal
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function useClock(?Closure $clock): void
    {
        if ($clock instanceof Closure && ! (function_exists('app') && app()->runningUnitTests())) {
            throw new LogicException('StreamDeadline::useClock() is a test seam and is refused outside unit tests.');
        }

        self::$clock = $clock;
    }

    public static function now(): float
    {
        return self::$clock instanceof Closure ? (float) (self::$clock)() : hrtime(true) / 1_000_000_000;
    }

    /**
     * `timeout` (connecting and the response headers) and `read_timeout` (each
     * read of the body) longer than the deadline, zero or unset would let a
     * silent connection outlive the deadline by that much; each is lowered to
     * the deadline. A stream that finishes within the deadline never waits
     * longer than that for its headers or for one read, so it is unaffected.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    protected static function boundReadTimeouts(array $options, float $seconds): array
    {
        foreach (['timeout', 'read_timeout'] as $key) {
            $current = $options[$key] ?? null;

            if (! is_numeric($current) || (float) $current <= 0 || (float) $current > $seconds) {
                $options[$key] = $seconds;
            }
        }

        return $options;
    }

    protected static function validSeconds(mixed $value, string $source): ?float
    {
        if (is_bool($value) || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            throw new PrismException($source.' must be a finite number of seconds, zero or greater; zero turns the total stream deadline off.');
        }

        return (float) $value > 0 ? (float) $value : null;
    }
}
