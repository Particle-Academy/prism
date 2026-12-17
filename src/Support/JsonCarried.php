<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use JsonSerializable;
use stdClass;
use Throwable;

/**
 * Whether JSON carries a value as itself, at every depth: null, a boolean, an
 * integer, a finite float, UTF-8 text, and arrays or plain objects of those,
 * or a JsonSerializable whose output is one of those.
 *
 * json_encode() alone is not that test. It writes a closure, or an object
 * whose properties are not public, as `{}` or a partial map, and so would
 * record and send a value that is not the one the tool returned. The same
 * rule as prism-harness's JsonCarried.
 *
 * @internal
 */
class JsonCarried
{
    /** JSON's own default depth. */
    protected const MAX_DEPTH = 512;

    public static function holds(mixed $value): bool
    {
        return static::within($value, 0);
    }

    protected static function within(mixed $value, int $depth): bool
    {
        if ($depth >= static::MAX_DEPTH) {
            return false;
        }

        return match (true) {
            $value === null, is_bool($value), is_int($value) => true,
            is_float($value) => is_finite($value),
            is_string($value) => mb_check_encoding($value, 'UTF-8'),
            is_array($value) => static::entries($value, $depth),
            // A plain object, as decoded JSON holds one: written as itself.
            $value instanceof stdClass => static::entries(get_object_vars($value), $depth),
            $value instanceof JsonSerializable => static::serialised($value, $depth),
            default => false,
        };
    }

    /** @param array<array-key, mixed> $entries */
    protected static function entries(array $entries, int $depth): bool
    {
        foreach ($entries as $key => $entry) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                return false;
            }

            if (! static::within($entry, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    protected static function serialised(JsonSerializable $value, int $depth): bool
    {
        try {
            $output = $value->jsonSerialize();
        } catch (Throwable) {
            return false;
        }

        return static::within($output, $depth + 1);
    }
}
