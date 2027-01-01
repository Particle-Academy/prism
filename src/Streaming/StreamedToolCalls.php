<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Closure;

class StreamedToolCalls
{
    /**
     * Find the tool call a streamed delta belongs to, and add it to the list if it is a new one.
     *
     * A different id at the same index is a new call. A delta without an id, or with
     * one that is already known, continues a call.
     *
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @param  (Closure(): string)|null  $generateId
     * @return int The key of the call in the list
     */
    public static function locate(array &$toolCalls, mixed $index, mixed $id, ?Closure $generateId = null): int
    {
        $index = self::normalizeIndex($index);
        $id = self::normalizeId($id);
        $latest = null;

        foreach ($toolCalls as $key => $toolCall) {
            if ($toolCall['index'] !== $index) {
                continue;
            }

            if ($id !== null && $toolCall['sent_id'] === $id) {
                return $key;
            }

            $latest = $key;
        }

        if ($latest === null || ($id !== null && $toolCalls[$latest]['sent_id'] !== null)) {
            return self::start($toolCalls, $index, $id, $generateId);
        }

        if ($id !== null) {
            $toolCalls[$latest]['id'] = $toolCalls[$latest]['sent_id'] = $id;
        }

        return $latest;
    }

    /**
     * Add a new tool call to the list. It gets a generated id until the provider sends one.
     *
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @param  (Closure(): string)|null  $generateId
     * @return int The key of the call in the list
     */
    public static function start(array &$toolCalls, mixed $index, mixed $id, ?Closure $generateId = null): int
    {
        $index = self::normalizeIndex($index);
        $id = self::normalizeId($id);
        $key = count($toolCalls);

        $toolCalls[$key] = [
            'index' => $index,
            'id' => $id ?? ($generateId instanceof Closure ? $generateId() : EventID::generate('call')),
            'sent_id' => $id,
        ];

        return $key;
    }

    protected static function normalizeIndex(mixed $index): int
    {
        return is_numeric($index) ? (int) $index : 0;
    }

    protected static function normalizeId(mixed $id): ?string
    {
        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }
}
