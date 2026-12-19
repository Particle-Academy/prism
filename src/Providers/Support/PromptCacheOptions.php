<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Support;

use Prism\Prism\Exceptions\PrismException;

/**
 * Validated prompt-cache routing options for providers with automatic prefix
 * caching (OpenAI, Mistral).
 *
 * The body is an allowlist, so an option it does not carry is dropped with
 * nothing reporting it. These are carried, and checked before sending: a value
 * the provider would refuse is refused here, by name, rather than as a 400.
 */
class PromptCacheOptions
{
    public const MAX_KEY_LENGTH = 64;

    /** @var list<string> */
    public const RETENTIONS = ['in_memory', '24h'];

    /**
     * `prompt_cache_key`: a string of 1 to 64 characters, or null when unset.
     */
    public static function key(mixed $value, string $provider): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::MAX_KEY_LENGTH) {
            throw PrismException::coded('invalid_provider_option', sprintf(
                '%s: prompt_cache_key must be a valid UTF-8 string of 1 to %d characters.',
                $provider,
                self::MAX_KEY_LENGTH,
            ));
        }

        return $value;
    }

    /**
     * `prompt_cache_retention`: `in_memory` or `24h`, or null when unset.
     */
    public static function retention(mixed $value, string $provider): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! in_array($value, self::RETENTIONS, true)) {
            throw PrismException::coded('invalid_provider_option', sprintf(
                '%s: prompt_cache_retention must be one of: %s.',
                $provider,
                implode(', ', self::RETENTIONS),
            ));
        }

        return $value;
    }
}
