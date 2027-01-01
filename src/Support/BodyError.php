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
    /**
     * The fields in which the providers write what was asked for. A `message`
     * that is a text belongs to an error.
     */
    protected const ANSWERS = ['choices', 'candidates', 'output', 'message', 'content', 'data', 'embedding', 'embeddings', 'predictions', 'results', 'text'];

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

    /**
     * Whether a whole reply is an error. An error field that gives no reason is
     * none beside an answer; where nothing else came, it is why nothing came.
     *
     * @param  string  ...$also  further fields that hold what was asked for
     */
    public static function endsReply(
        #[\SensitiveParameter] mixed $data,
        string ...$also
    ): bool {
        if (self::in($data)) {
            return true;
        }

        return self::givesNoReason($data) && ! self::holdsAnswer($data, $also);
    }

    /** As message(), for a whole reply. */
    public static function messageOfReply(#[\SensitiveParameter] mixed $data, string $unknown = 'Unknown error'): ?string
    {
        return self::message($data, $unknown) ?? (self::endsReply($data) ? $unknown : null);
    }

    /** Whether the error field holds something, and that says nothing. */
    public static function givesNoReason(#[\SensitiveParameter] mixed $data): bool
    {
        $error = data_get($data, 'error');

        return ($error === [] || $error) && ! self::holds($error);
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

    /** @param  array<array-key, string>  $also */
    protected static function holdsAnswer(mixed $data, array $also): bool
    {
        foreach ([...self::ANSWERS, ...$also] as $field) {
            $value = data_get($data, $field);

            if ((is_array($value) && $value !== []) || ($field !== 'message' && is_string($value) && trim($value) !== '')) {
                return true;
            }
        }

        return false;
    }

    protected static function isEmpty(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, static fn (mixed $part): bool => ! self::isEmpty($part)) === [];
        }

        return ! $value || (is_string($value) && trim($value) === '');
    }
}
