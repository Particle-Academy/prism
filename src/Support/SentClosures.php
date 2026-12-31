<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Throwable;

/**
 * Whether every closure in a value can be identified by its place in the source.
 *
 * A closure is serialized as the code found at its first line. That is certain when no other
 * function starts there and none starts on its last line. Everything else counts as uncertain,
 * also a file that cannot be read, or that changed after this process started.
 *
 * @internal
 */
class SentClosures
{
    /** Looking further would cost more than running the tool in this process. */
    private const MOST_VALUES = 100_000;

    /** @var array<string, array<int, int>|null> the number of functions that start on each line, by file */
    private array $starts = [];

    public function identifiable(mixed $sent): bool
    {
        try {
            return $this->everyClosureIsIdentifiable($sent);
        } catch (Throwable) {
            return false;
        }
    }

    private function everyClosureIsIdentifiable(mixed $sent): bool
    {
        /** @var list<mixed> $waiting */
        $waiting = [$sent];
        $seen = [];

        for ($looked = 0; $waiting !== []; $looked++) {
            if ($looked === self::MOST_VALUES) {
                return false;
            }

            $value = array_pop($waiting);

            if (is_object($value)) {
                if (isset($seen[spl_object_id($value)])) {
                    continue;
                }

                $seen[spl_object_id($value)] = $value;
            }

            if ($value instanceof Closure) {
                $closure = new ReflectionClosure($value);

                if (! $this->isAloneOnItsLines($closure)) {
                    return false;
                }

                $closure->getCode();
                $value = [$closure->getStaticVariables(), $closure->isBindingRequired() ? $closure->getClosureThis() : null];
            }

            if (is_array($value) || is_object($value)) {
                foreach ((array) $value as $held) {
                    if (is_array($held) || is_object($held)) {
                        $waiting[] = $held;
                    }
                }
            }
        }

        return true;
    }

    private function isAloneOnItsLines(ReflectionClosure $closure): bool
    {
        $file = $closure->getFileName();
        $first = $closure->getStartLine();
        $last = $closure->getEndLine();

        if ($file === false || $first === false || $last === false) {
            return false;
        }

        $starts = $this->starts[$file] ??= $this->startsIn($file);

        return $starts !== null
            && ($starts[$first] ?? 0) === 1
            && ($last === $first || ! isset($starts[$last]));
    }

    /** @return array<int, int>|null */
    private function startsIn(string $file): ?array
    {
        clearstatcache(true, $file);
        $changed = is_file($file) ? max((int) filemtime($file), (int) filectime($file)) : 0;
        $source = $changed >= (int) ($_SERVER['REQUEST_TIME'] ?? 0) ? false : @file_get_contents($file);

        if ($source === false) {
            return null;
        }

        $starts = [];

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && ($token[0] === T_FN || $token[0] === T_FUNCTION)) {
                $starts[$token[2]] = ($starts[$token[2]] ?? 0) + 1;
            }
        }

        return $starts;
    }
}
