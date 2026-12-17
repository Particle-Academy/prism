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

    public const DUPLICATE_MESSAGE = 'Two tool calls or two tool results in this request would be sent with the same id, so they could not be told apart.';

    public const UNRESOLVED_MESSAGE = 'A tool result in this request names a tool call under a call id that call was not sent with, so it could not be paired.';

    /**
     * Anthropic messages: two tool_use blocks sharing an id, or two
     * tool_result blocks sharing a tool_use_id, leave calls and results
     * ambiguous. Refused across the whole request before it is sent, naming
     * neither the ids nor the input (prism-ts's code and text).
     *
     * @param  array<array-key, mixed>  $messages
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function refuseDuplicatesInBlocks(array $messages): void
    {
        $blocks = [];

        foreach ($messages as $message) {
            $content = is_array($message) ? ($message['content'] ?? null) : null;

            foreach (is_array($content) ? $content : [] as $block) {
                if (is_array($block)) {
                    $blocks[] = $block;
                }
            }
        }

        self::refuseRepeated($blocks, 'tool_use', 'id', countEmpty: true);
        self::refuseRepeated($blocks, 'tool_result', 'tool_use_id', countEmpty: true);
    }

    /**
     * Chat-completions messages: two tool calls sharing an id (within one
     * assistant message or across several), or two tool results naming the
     * same tool_call_id, leave calls and results ambiguous. A result is read
     * from a `tool` message's `tool_call_id`, and from each `tool_result`
     * entry of its content where a provider sends results that way. An empty
     * id is no id, and is left to the provider, as prism-ts does.
     *
     * @param  array<array-key, mixed>  $messages
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function refuseDuplicatesInChat(array $messages): void
    {
        $calls = [];
        $results = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            $toolCalls = $message['tool_calls'] ?? null;

            foreach (is_array($toolCalls) ? $toolCalls : [] as $toolCall) {
                if (is_array($toolCall)) {
                    $calls[] = ['type' => 'call', 'id' => $toolCall['id'] ?? null];
                }
            }

            if (($message['role'] ?? null) !== 'tool') {
                continue;
            }

            if (array_key_exists('tool_call_id', $message)) {
                $results[] = ['type' => 'result', 'id' => $message['tool_call_id']];
            }

            $content = $message['content'] ?? null;

            foreach (is_array($content) ? $content : [] as $block) {
                if (is_array($block) && array_key_exists('tool_call_id', $block)) {
                    $results[] = ['type' => 'result', 'id' => $block['tool_call_id']];
                }
            }
        }

        self::refuseRepeated($calls, 'call', 'id', countEmpty: false);
        self::refuseRepeated($results, 'result', 'id', countEmpty: false);
    }

    /**
     * OpenAI Responses items: two function_call items sharing a call_id, two
     * function_call_output items sharing one, or two function_call items
     * sharing an item id. An item id is optional on input, so only a
     * non-empty one can repeat.
     *
     * @param  array<array-key, mixed>  $items
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function refuseDuplicatesInItems(array $items): void
    {
        $items = array_values(array_filter($items, is_array(...)));

        self::refuseRepeated($items, 'function_call', 'call_id', countEmpty: true);
        self::refuseRepeated($items, 'function_call_output', 'call_id', countEmpty: true);
        self::refuseRepeated($items, 'function_call', 'id', countEmpty: false);
    }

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

    /**
     * Refuses two entries of $type whose string $key is equal. A value that is
     * not a string is not an id, and is left to the checks that refuse it.
     *
     * @param  array<array-key, array<array-key, mixed>>  $entries
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected static function refuseRepeated(array $entries, string $type, string $key, bool $countEmpty): void
    {
        $seen = [];

        foreach ($entries as $entry) {
            $id = $entry[$key] ?? null;
            if (($entry['type'] ?? null) !== $type) {
                continue;
            }
            if (! is_string($id)) {
                continue;
            }
            if (! $countEmpty && $id === '') {
                continue;
            }

            if (isset($seen[$id])) {
                throw PrismException::coded('duplicate_tool_call_id', self::DUPLICATE_MESSAGE);
            }

            $seen[$id] = true;
        }
    }
}
