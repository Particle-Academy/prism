<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;

/**
 * A call of the model that does not run is said, never left out of a reply
 * that looks complete. A reply that was cut off, filtered or failed says so
 * with its finish reason. For any other end the caller gets an error.
 *
 * @internal
 */
class LostToolCall
{
    /** With these Gemini says that there was a call, also when the reply holds none. */
    protected const REASONS = ['UNEXPECTED_TOOL_CALL', 'TOO_MANY_TOOL_CALLS'];

    /**
     * @param  mixed  $reason  the finish reason as the provider wrote it
     * @return string|null what to tell the caller, or null when no call was lost
     */
    public static function text(mixed $reason, FinishReason $finishReason, bool $hasToolCalls): ?string
    {
        if (! in_array($finishReason, [FinishReason::Other, FinishReason::Unknown], true)) {
            return null;
        }

        if (! $hasToolCalls) {
            return in_array($reason, self::REASONS, true) ? "the reply ended as \"{$reason}\", so a call of the model did not run" : null;
        }

        return 'the reply holds a function call but '.match (true) {
            $reason === null, $reason === '' => 'gives no finish reason',
            is_string($reason) && preg_match('/\A[A-Za-z_]{1,64}\z/', $reason) === 1 => "ended as \"{$reason}\"",
            default => 'ended for an unknown reason',
        }.', so none of its calls ran';
    }

    /**
     * For a reply that is not streamed. A stream does the same with
     * ReportsStreamErrors::refuseLostCall().
     *
     * @param  mixed  $reason  the finish reason as the provider wrote it
     *
     * @throws PrismException
     */
    public static function refuse(string $provider, mixed $reason, FinishReason $finishReason, bool $hasToolCalls): void
    {
        $text = self::text($reason, $finishReason, $hasToolCalls);

        if ($text !== null) {
            throw new PrismException("{$provider}: {$text}.");
        }
    }
}
