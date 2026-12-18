<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use JsonException;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\ValueObjects\ToolCall;
use stdClass;

/**
 * Checks on stored provider content before it is replayed.
 *
 * @internal
 */
class ReplayGuards
{
    /** Deeper than any request a provider accepts; json_encode stops at 512. */
    public const MAX_DEPTH = 512;

    /** 2^53: every whole float below it is exactly one integer. */
    protected const EXACT_INTEGER_LIMIT = 9007199254740992.0;

    /**
     * A value as the request writes it, so equal values compare equal however
     * they are held (key order of objects aside, which a decoder ignores) and
     * however a number was written: a whole number held as a float (10.0,
     * 1e2, -0.0) is the same number as the integer. This form is only ever
     * compared; what is sent is the call's own arguments.
     * A value that cannot be written whole (invalid text, a non-finite
     * number, nesting deeper than a request holds) has no such form.
     *
     * @throws PrismStoredContentRefused
     */
    public static function canonical(mixed $value): string
    {
        $normalize = function (mixed $value, int $depth) use (&$normalize): mixed {
            if ($depth > self::MAX_DEPTH) {
                throw new PrismStoredContentRefused;
            }

            if ($value instanceof JsonSerializable) {
                $value = $value->jsonSerialize();
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < self::EXACT_INTEGER_LIMIT) {
                return (int) $value;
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
            return json_encode($normalize($value, 0), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }
    }

    /**
     * A call's arguments as every replay of it sends them (unusable arguments
     * as none), so stored content is compared with, and replaced by, exactly
     * what the call itself would send.
     *
     * @throws PrismStoredContentRefused
     */
    public static function callArguments(ToolCall $toolCall): stdClass
    {
        try {
            $decoded = json_decode($toolCall->replayableArgumentsText(), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }

        return $decoded instanceof stdClass ? $decoded : new stdClass;
    }

    /**
     * An object as the map it writes (a stored input a host decoded as an
     * object), so it is read as a call reads its arguments; anything else as is.
     *
     * @throws PrismStoredContentRefused
     */
    public static function asArray(mixed $value): mixed
    {
        if (! is_object($value)) {
            return $value;
        }

        try {
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrismStoredContentRefused;
        }
    }
}
