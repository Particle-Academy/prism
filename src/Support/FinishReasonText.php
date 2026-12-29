<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * The finish reason as the provider wrote it. Anything but a text that says
 * something is none: a chunk or a reply with an empty reason gave no reason.
 *
 * @internal
 */
class FinishReasonText
{
    public static function of(mixed $reason): ?string
    {
        return is_string($reason) && $reason !== '' ? $reason : null;
    }
}
