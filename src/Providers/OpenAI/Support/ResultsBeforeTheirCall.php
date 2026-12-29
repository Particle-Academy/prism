<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Support;

/**
 * A stored conversation can hold a result whose call was cut away, and later a
 * call under the same call_id. While that call has no result of its own, the
 * earlier result is not sent: it is not the call's answer.
 *
 * A request that continues a stored response is sent whole, since such a result
 * can answer a call of that response; a later open call under the same call_id
 * then still stands behind it.
 *
 * @internal
 */
class ResultsBeforeTheirCall
{
    /**
     * @param  array<int, mixed>  $items  the input of a Responses request
     * @return array<int, mixed>
     */
    public static function leftOut(array $items): array
    {
        $before = $open = [];

        foreach ($items as $index => $item) {
            $callId = is_array($item) ? $item['call_id'] ?? null : null;

            if (! is_string($callId)) {
                continue;
            }

            match ($item['type'] ?? null) {
                'function_call' => $open[$callId] = ($open[$callId] ?? 0) + 1,
                'function_call_output' => isset($open[$callId])
                    ? $open[$callId] = max(0, $open[$callId] - 1)
                    : $before[$callId][] = $index,
                default => null,
            };
        }

        $left = [];

        foreach ($before as $callId => $places) {
            if (($open[$callId] ?? 0) > 0) {
                $left += array_flip($places);
            }
        }

        return $left === [] ? $items : array_values(array_diff_key($items, $left));
    }
}
