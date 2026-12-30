<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Error;
use Exception;
use ReflectionProperty;
use Throwable;

/**
 * Takes the arguments out of the stack trace of an error that leaves Prism.
 *
 * With `zend.exception_ignore_args` off, PHP keeps the arguments of every call
 * in the trace, and a request carries its credentials through calls of Laravel
 * and Guzzle that Prism cannot mark as sensitive, in arrays and in objects.
 *
 * The rule: an error has no arguments of Prism's calls, whoever threw it, when
 * it leaves one of these or comes from one of these:
 *
 * - building and sending a request with Prism (text, structured, embeddings,
 *   images, audio, moderation, fill-in-the-middle, files, batch), with its
 *   streams, responses and broadcasts;
 * - listModels(), projectPayload(), cache() and ocr() of a provider;
 * - a media download, a tool, Prism Server;
 * - what Prism reports, or gives to a callback, a listener, a retry decision or
 *   an error renderer.
 *
 * A new one of these cleans its error where it leaves.
 *
 * An error raised before a method of Prism starts can still hold the values of
 * that call: a value is missing or has the wrong type, an object cannot be
 * turned into text, or the method does not exist. That is why a parameter a
 * provider config can land in is marked as sensitive: the config is hidden
 * there, unless more values are given than the method takes.
 *
 * Only the calls Prism made are cleaned, up to the outermost call into Prism.
 * What the app did before that keeps its arguments. The error stays the same
 * object, with its class, message, code, file and line.
 *
 * @internal
 */
class TraceArguments
{
    /**
     * @template T of Throwable
     *
     * @param  T  $error
     * @return T the same error
     */
    public static function remove(Throwable $error): Throwable
    {
        $seen = [];

        for ($each = $error; $each instanceof Throwable && ! isset($seen[spl_object_id($each)]); $each = $each->getPrevious()) {
            $seen[spl_object_id($each)] = true;

            try {
                self::clean($each);
            } catch (Throwable) {
                // The error itself matters more than its trace.
            }
        }

        return $error;
    }

    /**
     * Calls what always throws, and throws its error on without the arguments.
     *
     * @param  Closure(): never  $throw
     *
     * @throws Throwable
     */
    public static function fromThrown(Closure $throw): never
    {
        try {
            $throw();
        } catch (Throwable $error) {
            throw self::remove($error);
        }
    }

    protected static function clean(Throwable $error): void
    {
        $trace = $error->getTrace();
        $outermost = null;

        foreach ($trace as $at => $frame) {
            if (str_starts_with($frame['class'] ?? $frame['function'], 'Prism\\Prism\\')) {
                $outermost = $at;
            }
        }

        if ($outermost === null || array_column($trace, 'args') === []) {
            return;
        }

        foreach (array_keys($trace) as $at) {
            if ($at <= $outermost) {
                unset($trace[$at]['args']);
            }
        }

        (new ReflectionProperty($error instanceof Error ? Error::class : Exception::class, 'trace'))->setValue($error, $trace);
    }
}
