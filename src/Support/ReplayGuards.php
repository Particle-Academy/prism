<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use JsonException;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;

/**
 * Checks on stored provider content before it is replayed.
 *
 * @internal
 */
class ReplayGuards
{
    /** Deeper than any request a provider accepts; json_encode stops at 512. */
    public const MAX_DEPTH = 512;

    /**
     * A value as the request writes it, so equal values compare equal however
     * they are held (key order of objects aside, which a decoder ignores).
     * A value that cannot be written whole (invalid text, a non-finite
     * number, nesting deeper than a request holds) has no such form.
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    public static function canonical(mixed $value): string
    {
        $normalize = function (mixed $value, int $depth) use (&$normalize): mixed {
            if ($depth > self::MAX_DEPTH) {
                throw PrismException::unreplayableStoredContent();
            }

            if ($value instanceof JsonSerializable) {
                $value = $value->jsonSerialize();
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if (! is_array($value)) {
                return $value;
            }

            $value = array_map(fn (mixed $item): mixed => $normalize($item, $depth + 1), $value);

            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return $value;
        };

        try {
            return json_encode($normalize($value, 0), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            throw PrismException::unreplayableStoredContent();
        }
    }
}
