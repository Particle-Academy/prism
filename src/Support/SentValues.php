<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Queue\QueueableCollection;
use Illuminate\Contracts\Queue\QueueableEntity;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Carbon as LaravelCarbon;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Tool;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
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
    /** Looking through more than this takes too long. */
    private const MOST_VALUES = 10_000;

    private const DATES = [DateTime::class, DateTimeImmutable::class, Carbon::class, CarbonImmutable::class, LaravelCarbon::class];

    /** The handler of a tool in an array of its properties. */
    private const HANDLER = "\0*\0fn";

    /** @var array<class-string, bool> */
    private array $classes = [];

    private readonly LoadedCode $code;

    private readonly SentCode $sources;

    public function __construct(?LoadedCode $code = null)
    {
        $this->code = $code ?? LoadedCode::ofThisProcess();
        $this->sources = new SentCode;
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

    protected function isKnown(mixed $sent): bool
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
    protected function sentWith(Closure $closure): ?array
    {
        $function = new ReflectionClosure($closure);
        $scope = $function->getClosureScopeClass();

        // Both read the source, so they come before the question whether the file has changed.
        if (! $this->sources->isExact($function)
            || ! $this->code->isUnchanged((string) $function->getFileName())
            || ($scope instanceof ReflectionClass && ! $this->arrives($scope))) {
            return null;
        }

        if ($function->isBindingRequired()) {
            return [$function->getUseVariables(), $function->getClosureThis()];
        }

        // Without its object a closure belongs to the class that declares it, not to the one it was called on.
        return $function->getClosureCalledClass()?->getName() === $scope?->getName() ? [$function->getUseVariables()] : null;
    }

    /** @return array<array-key, mixed>|null null for an object that is not known to arrive as it is */
    protected function heldBy(object $object): ?array
    {
        $class = new ReflectionClass($object);

        if (PHP_VERSION_ID >= 80400 && (new ReflectionMethod($class, 'isUninitializedLazyObject'))->invoke($class, $object)) {
            return null;
        }

        if ($object::class === stdClass::class) {
            return (array) $object;
        }

        if ($object instanceof DateTimeInterface && in_array($object::class, self::DATES, true)) {
            // A date is sent as its text and zone. Whatever else was set on it may get lost, and one text can stand for two times.
            $sent = new ($object::class)($object->format('Y-m-d H:i:s.u'), new DateTimeZone($this->partsOf($object)['timezone']));

            return $sent->getTimestamp() === $object->getTimestamp() && $this->partsOf($sent) === $this->partsOf($object) ? [] : null;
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
    protected function partsOf(object $date): array
    {
        return array_diff_key((array) $date, ["\0*\0constructedObjectId" => true]);
    }

    /** A handler given by its name is looked up again in the other process. */
    protected function isNamedInUnchangedCode(mixed $handler): bool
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
    protected function arrives(ReflectionClass $class): bool
    {
        return $this->classes[$class->getName()] ??= ! $class->isAnonymous()
            // Laravel sends the last two by their key.
            && ! array_intersect($class->getInterfaceNames(), [Serializable::class, QueueableEntity::class, QueueableCollection::class])
            && array_filter(['__serialize', '__unserialize', '__sleep', '__wakeup'], $class->hasMethod(...)) === []
            && $this->isUnchanged($class);
    }

    /** @param  ReflectionClass<object>  $class */
    protected function isUnchanged(ReflectionClass $class): bool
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

    /** Laravel changes only what it can load again by its key, and that is not accepted. */
    protected function sendsCapturedValuesAsTheyAre(): bool
    {
        $change = Native::$transformUseVariables;

        return $change === null
            || (new ReflectionFunction($change))->getClosureScopeClass()?->getName() === QueueServiceProvider::class;
    }
}
