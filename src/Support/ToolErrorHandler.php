<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Tool;
use Throwable;

class ToolErrorHandler
{
    protected const FALLBACK_MESSAGE = 'The tool failed.';

    /** @var (Closure(Throwable, Tool, array<int|string, mixed>): mixed)|null */
    protected static ?Closure $handler = null;

    /**
     * @param  (Closure(Throwable, Tool, array<int|string, mixed>): mixed)|null  $handler
     */
    public static function register(?Closure $handler): void
    {
        self::$handler = $handler;
    }

    /**
     * What the application tells the model, or null when it has no handler.
     *
     * @param  array<int|string, mixed>  $params
     */
    public static function message(Throwable $error, Tool $tool, array $params): ?string
    {
        if (! self::$handler instanceof Closure) {
            return null;
        }

        try {
            $message = (self::$handler)($error, $tool, $params);
        } catch (Throwable $handlerError) {
            // Nobody else sees these two, and a failing report must not replace the answer
            rescue(fn () => report($handlerError), report: false);
            rescue(fn () => report($error), report: false);

            return self::FALLBACK_MESSAGE;
        }

        return is_string($message) ? $message : self::FALLBACK_MESSAGE;
    }
}
