<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * The error a provider puts into the body of a reply with status 200.
 *
 * @internal
 */
class BodyError
{
    /** Whether the body holds an error. One whose values are all empty is none. */
    public static function in(#[\SensitiveParameter] mixed $data): bool
    {
        return self::holds(data_get($data, 'error'));
    }

    /** Whether the value of an error field says anything. */
    public static function holds(#[\SensitiveParameter] mixed $error): bool
    {
        return ! self::isEmpty($error);
    }

    /** The message of the error, or null when the body holds none. */
    public static function message(#[\SensitiveParameter] mixed $data, string $unknown = 'Unknown error'): ?string
    {
        if (! self::in($data)) {
            return null;
        }

        $error = data_get($data, 'error');

        if (is_array($error) && ! array_is_list($error)) {
            $error = $error['message'] ?? null;
        }

        return self::text($error) ?? $unknown;
    }

    /**
     * A message as one text. One in parts is joined; of a part with fields only
     * its own message is told, as the others can repeat what was sent.
     */
    public static function text(#[\SensitiveParameter] mixed $message): ?string
    {
        if (is_array($message)) {
            $parts = array_is_list($message) ? $message : [$message['message'] ?? $message['msg'] ?? null];
            $texts = array_filter(array_map(self::text(...), $parts), is_string(...));

            return $texts === [] ? null : implode(', ', $texts);
        }

        if (is_int($message) || is_float($message)) {
            return (string) $message;
        }

        return is_string($message) && trim($message) !== '' ? $message : null;
    }

    /** The error as `[type] message`; `$field` is where the provider writes the type. */
    public static function line(#[\SensitiveParameter] mixed $data, string $field = 'type'): string
    {
        return sprintf('[%s] %s', self::label(data_get($data, "error.{$field}")), self::message($data, 'unknown') ?? 'unknown');
    }

    public static function label(mixed $value, string $unknown = 'unknown'): string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : $unknown;
    }

    protected static function isEmpty(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, static fn (mixed $part): bool => ! self::isEmpty($part)) === [];
        }

        return ! $value || (is_string($value) && trim($value) === '');
    }
}
