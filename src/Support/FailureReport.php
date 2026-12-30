<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Throwable;

/** @internal The exception that ended an answer, for the app, while the answer still has to be ended. */
class FailureReport
{
    public static function send(Throwable $error): void
    {
        try {
            report(TraceArguments::remove($error));
        } catch (Throwable) {
            // A failing report must not take the place of the end of the answer.
        }
    }
}
