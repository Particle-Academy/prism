<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Streaming\ToolCallId;
use WeakMap;

/**
 * Ids given to tool calls a reply carried without one, as it is received.
 *
 * A call whose id is absent, "" or not a string gets a fresh id for its provider
 * (ToolCallId::resolve()), never one derived from the call. The id is minted
 * once per reply and call: every read of the same reply gives the same id, so
 * the call, its result and what is stored for replay all name it alike.
 */
class ReceivedToolCallIds
{
    /** @var WeakMap<object, array<string, string>>|null minted ids, by reply, then by list path, key and index */
    protected static ?WeakMap $minted = null;

    /**
     * $data with every call in the list at $path (the data itself when $path
     * is '') given an id under $key where it has none. Only arrays whose
     * `type` is $type count as calls when $type is given.
     *
     * @param  object  $reply  the reply $data was read from
     * @param  (Closure(): string)|null  $fallback  mints the id where the provider's form is not `<provider>_<ULID>`
     */
    public static function fill(
        object $reply,
        mixed $data,
        string $path,
        string $provider,
        string $key = 'id',
        ?string $type = null,
        ?Closure $fallback = null,
        string $format = '/\A.+\z/sD',
    ): mixed {
        $calls = $path === '' ? $data : data_get($data, $path);

        if (! is_array($calls)) {
            return $data;
        }

        self::$minted ??= new WeakMap;
        $minted = self::$minted[$reply] ?? [];
        $changed = false;

        foreach ($calls as $index => $call) {
            if (! is_array($call)) {
                continue;
            }
            if ($type !== null && ($call['type'] ?? null) !== $type) {
                continue;
            }
            if (ToolCallId::received($call[$key] ?? null) !== null) {
                continue;
            }

            $slot = $path."\n".$key."\n".$index;
            $minted[$slot] ??= ToolCallId::resolve(null, $provider, $fallback, $format);
            $calls[$index][$key] = $minted[$slot];
            $changed = true;
        }

        if (! $changed) {
            return $data;
        }

        self::$minted[$reply] = $minted;

        if ($path === '') {
            return $calls;
        }

        data_set($data, $path, $calls);

        return $data;
    }
}
