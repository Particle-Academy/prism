<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Prism\Prism\ValueObjects\Usage;

/**
 * Chat Completions usage, read the same way on text, structured and stream.
 *
 * Cached and cache-write tokens are reported INSIDE `prompt_tokens`, so both
 * are taken out of `promptTokens` and reported on their own, as the Responses
 * mapping does.
 */
class ChatCompletionsUsageMap
{
    /**
     * @param  array<string, mixed>  $usage  the response's `usage` object
     */
    public static function map(array $usage): Usage
    {
        // A count the provider reports is never negative; anything that is not
        // a non-negative number is read as absent rather than trusted.
        $cacheRead = static::count(data_get($usage, 'prompt_tokens_details.cached_tokens')) ?? 0;
        $cacheWrite = static::count(data_get($usage, 'prompt_tokens_details.cache_write_tokens'));

        return new Usage(
            promptTokens: max(0, (static::count(data_get($usage, 'prompt_tokens')) ?? 0) - $cacheRead - ($cacheWrite ?? 0)),
            completionTokens: static::count(data_get($usage, 'completion_tokens')) ?? 0,
            cacheWriteInputTokens: $cacheWrite,
            cacheReadInputTokens: $cacheRead ?: null,
        );
    }

    protected static function count(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
