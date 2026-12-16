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
        $cacheRead = (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0);
        $cacheWrite = data_get($usage, 'prompt_tokens_details.cache_write_tokens');

        return new Usage(
            promptTokens: max(0, (int) data_get($usage, 'prompt_tokens', 0) - $cacheRead - (int) $cacheWrite),
            completionTokens: (int) data_get($usage, 'completion_tokens', 0),
            cacheWriteInputTokens: $cacheWrite === null ? null : (int) $cacheWrite,
            cacheReadInputTokens: $cacheRead ?: null,
        );
    }
}
