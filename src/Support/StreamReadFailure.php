<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use ErrorException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use JsonException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use RuntimeException;
use Throwable;

/**
 * Tells a stream that broke off or sent something unreadable from every other
 * exception. One of the application is none, nor is the stream deadline it set.
 *
 * @internal
 */
class StreamReadFailure
{
    public static function is(Throwable $exception): bool
    {
        // PSR-7 reports a failed read as a plain RuntimeException, PHP as a
        // warning. Newer versions of Guzzle have a class for a read that timed
        // out. Any other class is somebody else's.
        $known = $exception instanceof PrismStreamDecodeException
            || $exception instanceof ConnectionException
            || $exception instanceof GuzzleException
            || str_starts_with($exception::class, 'GuzzleHttp\\')
            || in_array($exception::class, [RuntimeException::class, ErrorException::class, JsonException::class], true);

        // A body wraps whatever was thrown while it was read, also what the
        // application threw.
        $previous = $exception->getPrevious();

        return $known && (! $previous instanceof Throwable || self::is($previous));
    }
}
