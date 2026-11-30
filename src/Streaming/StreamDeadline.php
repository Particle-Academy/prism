<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;

/**
 * The total wall-clock deadline of one streamed request.
 */
final class StreamDeadline
{
    /** The client option that sets the deadline explicitly, in seconds. */
    public const OPTION = 'stream_deadline';

    private static ?Closure $clock = null;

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
