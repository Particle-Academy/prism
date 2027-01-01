<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use ErrorException;
use JsonException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use RuntimeException;
use Throwable;

/**
 * Tells a stream that broke off or sent something unreadable from every other
 * exception. PSR-7 reports a failed read as a plain RuntimeException and PHP as
 * a warning, two classes the application can throw as well, for example to stop
 * the run. They count only with the text a failed read has. In doubt it is no
 * failed read, and neither is the stream deadline.
 *
 * @internal
 */
class StreamReadFailure
{
    public static function is(Throwable $exception): bool
    {
        $known = match ($exception::class) {
            RuntimeException::class => preg_match('/\A(Unable to read (from stream|stream contents)(:|\z)|Stream is detached\z|The stream sent nothing for )/', $exception->getMessage()) === 1,
            ErrorException::class => preg_match('/\A(fread|fgets|feof|stream_[a-z_]+)\(/', $exception->getMessage()) === 1,
            // Guzzle has classes of its own, such as one for a read that timed out.
            default => $exception instanceof PrismStreamDecodeException || str_starts_with($exception::class, 'GuzzleHttp\\'),
        };

        // A body wraps whatever was thrown while it was read, also what the
        // application threw.
        $previous = $exception->getPrevious();

        return $known && (! $previous instanceof Throwable
            || ($exception instanceof PrismStreamDecodeException && $previous::class === JsonException::class)
            || self::is($previous));
    }
}
