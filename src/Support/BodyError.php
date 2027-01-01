<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * The error a provider puts into the body of a reply with status 200.
 *
 * @internal
 */
class BodyError
{
    /** The message of the error, or null when the body holds none. */
    public static function message(#[\SensitiveParameter] mixed $data): ?string
    {
        $error = data_get($data, 'error');

        if (! $error) {
            return null;
        }

        $message = is_array($error) ? ($error['message'] ?? null) : $error;

        return is_string($message) && $message !== '' ? $message : 'Unknown error';
    }
}
