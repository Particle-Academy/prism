<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismException;

/**
 * A tool call or result id is what pairs a call with its answer. An id that is
 * not well-formed UTF-8 cannot be sent as JSON as it is: one encoder refuses
 * it, another replaces the bad bytes, and two ids that differ only there come
 * out equal. Either way the provider would pair what Prism did not check, so
 * such an id is refused before anything is sent, with prism-ts's code and text.
 */
class ToolCallIds
{
    public const MESSAGE = 'A tool call or tool result in this request has an id that is not a string, or is empty where an id is required, so it could not be paired.';

    /**
     * Refuses a string id that is not well-formed UTF-8. Anything else is left
     * to the provider's own handling, as before.
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    public static function assertSendable(mixed $id): void
    {
        if (is_string($id) && ! self::isWellFormedUtf8($id)) {
            throw PrismException::coded('invalid_tool_call_id', self::MESSAGE);
        }
    }

    /**
     * The ids a replayed stored block or item is paired by (`id`,
     * `tool_use_id`, `call_id`), on its top level, where every id pairing
     * reads lives.
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    public static function assertSendableIn(mixed $block): void
    {
        if (! is_array($block)) {
            return;
        }

        foreach (['id', 'tool_use_id', 'call_id'] as $key) {
            self::assertSendable($block[$key] ?? null);
        }
    }

    /**
     * Whether $value is a well-formed UTF-8 byte sequence (Unicode, Table
     * 3-7), read one byte at a time: no overlong form, no encoded surrogate,
     * nothing past U+10FFFF, no truncated sequence.
     */
    public static function isWellFormedUtf8(string $value): bool
    {
        $length = strlen($value);
        $i = 0;

        while ($i < $length) {
            $lead = ord($value[$i]);

            if ($lead < 0x80) {
                $i++;

                continue;
            }

            [$count, $low, $high] = match (true) {
                $lead >= 0xC2 && $lead <= 0xDF => [1, 0x80, 0xBF],
                $lead === 0xE0 => [2, 0xA0, 0xBF],
                ($lead >= 0xE1 && $lead <= 0xEC) || $lead === 0xEE || $lead === 0xEF => [2, 0x80, 0xBF],
                $lead === 0xED => [2, 0x80, 0x9F],
                $lead === 0xF0 => [3, 0x90, 0xBF],
                $lead >= 0xF1 && $lead <= 0xF3 => [3, 0x80, 0xBF],
                $lead === 0xF4 => [3, 0x80, 0x8F],
                default => [0, 0, 0],
            };

            if ($count === 0 || $i + $count >= $length) {
                return false;
            }

            // The second byte has the lead's own range; every later one is 80..BF.
            for ($k = 1; $k <= $count; $k++) {
                $byte = ord($value[$i + $k]);
                $min = $k === 1 ? $low : 0x80;
                $max = $k === 1 ? $high : 0xBF;

                if ($byte < $min || $byte > $max) {
                    return false;
                }
            }

            $i += $count + 1;
        }

        return true;
    }
}
