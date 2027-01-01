<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Maps;

use Prism\Prism\ValueObjects\Usage;

class UsageMap
{
    /**
     * `prompt_tokens` includes the cached tokens, which Prism reports apart.
     *
     * @param  array<string, mixed>  $usage
     */
    public static function map(array $usage): Usage
    {
        $cached = data_get($usage, 'prompt_tokens_details.cached_tokens');

        return new Usage(
            promptTokens: max(0, (int) data_get($usage, 'prompt_tokens') - (int) $cached),
            completionTokens: (int) data_get($usage, 'completion_tokens'),
            cacheReadInputTokens: $cached,
            thoughtTokens: data_get($usage, 'completion_tokens_details.reasoning_tokens'),
        );
    }
}
