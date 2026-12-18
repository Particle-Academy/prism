<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;
use Prism\Prism\Exceptions\PrismException;

/**
 * Preserve provider identities across deltas and resolve missing IDs once.
 *
 * An id is text. A received id that is absent, "" or any value that is not a
 * string (a number, a boolean, a list) counts as missing: it is never turned
 * into text, and the call is given one fresh id instead.
 */
class ToolCallId
{
    public static function remember(?string $current, mixed $incoming): ?string
    {
        return self::received($current) ?? self::received($incoming);
    }

    /**
     * The received id when it is non-empty text, otherwise null.
     */
    public static function received(mixed $id): ?string
    {
        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @param (Closure(): string)|null $fallback */
    public static function resolve(mixed $id, string $provider, ?Closure $fallback = null, string $format = '/\A.+\z/sD'): string
    {
        $id = self::received($id);

        if ($id !== null) {
            return $id;
        }
        $generated = $fallback instanceof Closure ? $fallback() : EventID::generate($provider);
        if ($generated === '' || preg_match($format, $generated) !== 1) {
            throw new PrismException('The generated streaming tool-call ID does not match the declared format.');
        }

        return $generated;
    }
}
