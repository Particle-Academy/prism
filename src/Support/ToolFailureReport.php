<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Throwable;

/** @internal The exception of a tool, for the app: the model is not told what it says. */
class ToolFailureReport
{
    public static function send(Throwable $error): void
    {
        try {
            report(TraceArguments::remove($error));
        } catch (Throwable) {
            // A failing report must not take the place of the tool's result.
        }
    }
}
