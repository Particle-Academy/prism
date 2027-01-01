<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismException;

/**
 * A name or an id as it is written into the path of a request. One that would
 * not stay the part of the path it is written into is refused before anything
 * is sent. The message does not repeat it.
 *
 * @internal
 */
class RequestPath
{
    /** A name that may have several segments, such as `models/gemini-3-pro`. */
    public static function name(#[\SensitiveParameter] string $value, string $what): string
    {
        // No name a provider gives holds a percent sign, so every encoded
        // character is refused, not only an encoded slash or dot.
        $plain = trim($value, '/') !== '' && preg_match('/\A[^?#%\\\\\p{Z}\p{C}]+\z/u', $value) === 1;

        if (! $plain || str_contains($value, '://') || array_intersect(explode('/', $value), ['.', '..']) !== []) {
            throw new PrismException("The {$what} cannot be part of a request path.");
        }

        return $value;
    }

    /** A name or an id that is one segment. */
    public static function segment(#[\SensitiveParameter] string $value, string $what): string
    {
        if (str_contains($value, '/')) {
            throw new PrismException("The {$what} cannot be part of a request path.");
        }

        return self::name($value, $what);
    }
}
