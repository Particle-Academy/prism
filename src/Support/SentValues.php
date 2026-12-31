<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use DateTime;
use DateTimeImmutable;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Carbon as LaravelCarbon;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Tool;
use ReflectionClass;
use ReflectionFunction;
use Serializable;
use stdClass;
use Throwable;
use UnitEnum;

/**
 * Whether a value is known to be the same code and classes after it is sent to another process.
 *
 * Only what is known to arrive unchanged is accepted. Everything else is not, also when it might.
 *
 * @internal
 */
class SentValues
{
    /** More than this does not fit into what the process driver can send. */
    private const MOST_VALUES = 10_000;

    private const DATES = [DateTime::class, DateTimeImmutable::class, Carbon::class, CarbonImmutable::class, LaravelCarbon::class];

    /** The handler of a tool in an array of its properties. */
    private const HANDLER = "\0*\0fn";

    /** The code of a sent closure has another name than the function it was. */
    private const NAME_OF_THE_FUNCTION = [T_FUNC_C, T_METHOD_C];

    /** @var array<string, array{starts: array<int, int>, names: array<int, true>, calls: array<int, list<string>>}> by file: on which lines functions start, ask for their name, and call a method of a class */
    private array $lines = [];

    /** @var array<class-string, bool> */
    private array $classes = [];

    private readonly LoadedCode $code;

    public function __construct(?LoadedCode $code = null)
    {
        $this->code = $code ?? LoadedCode::ofThisProcess();
    }

    public function arriveUnchanged(mixed $sent): bool
    {
        try {
            return $this->code->isUnchanged((string) (new ReflectionClass(CallsTools::class))->getFileName())
                && $this->sendsCapturedValuesAsTheyAre()
                && $this->isKnown($sent);
        } catch (Throwable) {
            return false;
        }
    }

    private function isKnown(mixed $sent): bool
    {
        /** @var list<array{mixed, bool}> $waiting each value, and whether a closure in its place arrives as a closure */
        $waiting = [[$sent, true]];
        $seen = [];
        $values = 0;

        while ($waiting !== []) {
            [$value, $staysClosure] = array_pop($waiting);

            if ($value instanceof Closure && ! $staysClosure) {
                return false;
            }

            if (is_object($value)) {
                if (isset($seen[spl_object_id($value)])) {
                    continue;
                }

                $seen[spl_object_id($value)] = $value;
            }

            $held = match (true) {
                is_array($value) => $value,
                $value instanceof Closure => $this->sentWith($value),
                is_object($value) => $this->heldBy($value),
                default => is_resource($value) ? null : [],
            };

            if ($held === null || ($values += count($held)) > self::MOST_VALUES) {
                return false;
            }

            // In an object a closure may arrive as an object of the serializer, or not at all. A tool takes that for its handler.
            $staysClosure = $value instanceof Closure || (is_array($value) && $staysClosure);

            foreach ($held as $name => $one) {
                if (! is_scalar($one) && $one !== null) {
                    $waiting[] = [$one, $staysClosure || ($value instanceof Tool && $name === self::HANDLER)];
                }
            }
        }

        return true;
    }

    /** @return array<array-key, mixed>|null null for a closure that is not known to arrive as it is */
    private function sentWith(Closure $closure): ?array
    {
        $function = new ReflectionClosure($closure);
        // Reads the source, so it comes before the question whether the file has changed.
        $function->getCode();
        $scope = $function->getClosureScopeClass();

        if (! $this->isAloneOnItsLines($function)) {
            return null;
        }

        // A function with a name does not arrive as a closure, unless it is a method.
        if ($scope instanceof ReflectionClass ? ! $this->arrives($scope) : ! str_contains($function->getName(), '{closure')) {
            return null;
        }

        if ($function->isBindingRequired()) {
            return [$function->getUseVariables(), $function->getClosureThis()];
        }

        // Without its object a closure belongs to the class that declares it, not to the one it was called on.
        return $function->getClosureCalledClass()?->getName() === $scope?->getName() && ! $this->mayCallItsObject($function)
            ? [$function->getUseVariables()]
            : null;
    }

    /** An object the closure does not name is not sent, but self::method() would still have been called on it. */
    private function mayCallItsObject(ReflectionClosure $closure): bool
    {
        if (($object = $closure->getClosureThis()) === null) {
            return false;
        }

        $class = new ReflectionClass($object);

        if ($class->hasMethod('__callStatic')) {
            return true;
        }

        foreach ($this->lines[(string) $closure->getFileName()]['calls'] as $line => $methods) {
            foreach ($line >= $closure->getStartLine() && $line <= $closure->getEndLine() ? $methods : [] as $method) {
                if ($class->hasMethod($method) && ! $class->getMethod($method)->isStatic()) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A closure is sent as the code found at its lines, which is certain when no other function starts there. */
    private function isAloneOnItsLines(ReflectionClosure $closure): bool
    {
        $file = $closure->getFileName();
        $first = $closure->getStartLine();
        $last = $closure->getEndLine();

        if ($file === false || $first === false || $last === false) {
            return false;
        }

        $lines = $this->lines[$file] ??= $this->linesOf($file);

        foreach (array_keys($lines['names']) as $line) {
            if ($line >= $first && $line <= $last) {
                return false;
            }
        }

        return $this->code->isUnchanged($file)
            && ($lines['starts'][$first] ?? 0) === 1
            && ($last === $first || ! isset($lines['starts'][$last]));
    }

    /** @return array{starts: array<int, int>, names: array<int, true>, calls: array<int, list<string>>} */
    private function linesOf(string $file): array
    {
        $starts = $names = $calls = [];
        $last = null;

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (! is_array($token) || in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $last = is_array($token) ? $last : null;

                continue;
            }

            if ($last === T_DOUBLE_COLON) {
                $calls[$token[2]][] = $token[1];
            } elseif ($token[0] === T_FN || $token[0] === T_FUNCTION) {
                $starts[$token[2]] = ($starts[$token[2]] ?? 0) + 1;
            } elseif (in_array($token[0], self::NAME_OF_THE_FUNCTION, true)) {
                $names[$token[2]] = true;
            }

            $last = $token[0];
        }

        return ['starts' => $starts, 'names' => $names, 'calls' => $calls];
    }

    /** @return array<array-key, mixed>|null null for an object that is not known to arrive as it is */
    private function heldBy(object $object): ?array
    {
        $class = new ReflectionClass($object);

        if (PHP_VERSION_ID >= 80400 && $class->isUninitializedLazyObject($object)) {
            return null;
        }

        if ($object instanceof stdClass && $object::class === stdClass::class) {
            return (array) $object;
        }

        if (in_array($object::class, self::DATES, true)) {
            return $this->partsOf($object) == $this->partsOf(unserialize(serialize($object))) ? [] : null;
        }

        if (! $this->arrives($class)) {
            return null;
        }

        if ($object instanceof UnitEnum) {
            return [];
        }

        $held = (array) $object;

        return $object instanceof Tool && ! $this->isNamedInUnchangedCode($held[self::HANDLER] ?? null) ? null : $held;
    }

    /** @return array<array-key, mixed> */
    private function partsOf(object $date): array
    {
        return array_diff_key((array) $date, ["\0*\0constructedObjectId" => true]);
    }

    /** A handler given by its name is looked up again in the other process. */
    private function isNamedInUnchangedCode(mixed $handler): bool
    {
        if (! is_string($handler) && ! is_array($handler)) {
            return true;
        }

        if (! is_callable($handler)) {
            return false;
        }

        $file = (new ReflectionFunction(Closure::fromCallable($handler)))->getFileName();

        return $file !== false && $this->code->isUnchanged($file);
    }

    /**
     * A class of the app that is serialized property by property, and looked up again by its name.
     *
     * @param  ReflectionClass<object>  $class
     */
    private function arrives(ReflectionClass $class): bool
    {
        return $this->classes[$class->getName()] ??= ! $class->isAnonymous()
            && ! $class->implementsInterface(Serializable::class)
            && array_filter(['__serialize', '__unserialize', '__sleep', '__wakeup'], $class->hasMethod(...)) === []
            && $this->isUnchanged($class);
    }

    /** @param  ReflectionClass<object>  $class */
    private function isUnchanged(ReflectionClass $class): bool
    {
        /** @var list<ReflectionClass<object>|false> $waiting */
        $waiting = [$class];

        while ($waiting !== []) {
            $part = array_pop($waiting);

            if ($part === false) {
                continue;
            }

            $file = $part->getFileName();

            if ($file === false || ! $this->code->isUnchanged($file)) {
                return false;
            }

            array_push($waiting, $part->getParentClass(), ...array_values($part->getTraits()));
        }

        return true;
    }

    /** Laravel changes captured models only, and those are not accepted. */
    private function sendsCapturedValuesAsTheyAre(): bool
    {
        $change = Native::$transformUseVariables;

        return $change === null
            || (new ReflectionFunction($change))->getClosureScopeClass()?->getName() === QueueServiceProvider::class;
    }
}
