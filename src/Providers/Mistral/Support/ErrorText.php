<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Mistral\Support;

/**
 * The message of an error. For a request with invalid fields Mistral sends one
 * entry for each of them: which field and what is wrong with it is told, the
 * refused value and everything else beside it is not.
 *
 * @internal
 */
class ErrorText
{
    public static function of(#[\SensitiveParameter] mixed $message): ?string
    {
        if (! is_array($message)) {
            return is_string($message) ? $message : null;
        }

        $details = $message['detail'] ?? $message;

        if (is_string($details)) {
            return $details;
        }

        $entries = [];

        foreach (is_array($details) ? (array_is_list($details) ? $details : [$details]) : [] as $entry) {
            $entry = is_array($entry) ? self::entry($entry) : [];

            if ($entry !== []) {
                $entries[] = $entry;
            }
        }

        if ($entries === []) {
            return null;
        }

        return json_encode(isset($message['detail']) ? ['detail' => $entries] : $entries, JSON_INVALID_UTF8_SUBSTITUTE) ?: null;
    }

    /**
     * @param  array<mixed>  $entry
     * @return array{type?: string, loc?: list<string|int>, msg?: string}
     */
    protected static function entry(#[\SensitiveParameter] array $entry): array
    {
        $told = [];

        if (is_string($entry['type'] ?? null)) {
            $told['type'] = $entry['type'];
        }

        if (is_array($entry['loc'] ?? null)) {
            $told['loc'] = array_values(array_filter($entry['loc'], fn (mixed $step): bool => is_string($step) || is_int($step)));
        }

        if (is_string($entry['msg'] ?? null)) {
            $told['msg'] = $entry['msg'];
        }

        return $told;
    }
}
