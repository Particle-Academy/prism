<?php

declare(strict_types=1);

namespace Tests\Fixtures\ErrorTrace;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionFunction;
use RuntimeException;
use SensitiveParameterValue;
use SplObjectStorage;
use Throwable;

/**
 * One call an app makes, the requests it sent, and the error it ended with.
 *
 * The values an error must not hold are made up. What is searched is the part
 * of each stack trace that lies above the app's own call.
 */
final readonly class Attempt
{
    public const URL = 'https://provider.test/v1';

    public const KEY = 'made-up-key-7c20';

    public const ORGANIZATION = 'made-up-organization-51ab';

    public const PROJECT = 'made-up-project-e8d4';

    public const OWN_HEADER = 'made-up-header-90f3';

    public const FILE_CONTENT = 'made-up-content-2b6e';

    public const PROMPT = 'made-up-prompt-d175';

    private const VALUES = [self::KEY, self::ORGANIZATION, self::PROJECT, self::OWN_HEADER, self::FILE_CONTENT, self::PROMPT];

    private const NOTE = 'a note of the app';

    /** @param list<string> $requests the method and path of each request sent, and the headers it lacked */
    private function __construct(public ?Throwable $error, public array $requests) {}

    /**
     * @param  list<Closure>|null  $answers  the answer to each request in turn; null: nothing is faked
     * @param  array<string, string>  $headers  the headers each request has to carry
     */
    public static function of(Closure $call, ?array $answers, array $headers = []): self
    {
        $requests = [];
        $events = new Dispatcher;
        $events->listen(RequestSending::class, static function (RequestSending $event) use (&$requests, $headers): void {
            $requests[] = self::describe($event->request, $headers);
        });
        // A client factory of its own: no answer of an earlier attempt is left.
        Http::swap(new Factory($events));

        if ($answers !== null) {
            Http::preventStrayRequests();
            Http::fake(static function () use (&$answers): mixed {
                $answer = array_shift($answers) ?? throw new RuntimeException('There is no answer for another request.');

                return $answer();
            });
        }

        $error = self::callFromApp(self::NOTE, $call);

        return new self($error, $requests);
    }

    /**
     * Whether the attempt says anything: exactly these requests went out, the
     * errors are of these classes, each passed through Prism, and PHP did keep
     * the arguments of calls.
     *
     * @param  list<string>  $requests
     * @param  list<class-string>  $classes  the error's, and those of its previous errors
     */
    public function counts(array $requests, array $classes): bool
    {
        if ($this->requests !== $requests || array_map(static fn (Throwable $error): string => $error::class, $this->errors()) !== $classes) {
            return false;
        }

        foreach ($this->errors() as $error) {
            if ($this->callsOfPrism($error) === [] || ($error->getTrace()[$this->appCall($error)]['args'][0] ?? null) !== self::NOTE) {
                return false;
            }
        }

        return true;
    }

    /** Whether the error was thrown inside a call into Prism, and the app's own call before that kept its arguments. */
    public function cameThroughPrism(): bool
    {
        return $this->error instanceof Throwable
            && $this->callsOfPrism($this->error) !== []
            && ($this->error->getTrace()[$this->appCall($this->error)]['args'][0] ?? null) === self::NOTE;
    }

    /** Whether no call of Prism in the traces has arguments left. */
    public function hasNoArguments(): bool
    {
        foreach ($this->errors() as $error) {
            if (array_column($this->callsOfPrism($error), 'args') !== []) {
                return false;
            }
        }

        return true;
    }

    /** Whether a made-up value stands in a message, or in a trace above the app's call. */
    public function holdsValue(): bool
    {
        foreach ($this->errors() as $error) {
            if ($this->find([$error->getMessage(), array_slice($error->getTrace(), 0, $this->appCall($error))])) {
                return true;
            }
        }

        return false;
    }

    /** The same questions about an error the app got in another way, such as in a callback. */
    public function about(?Throwable $error): self
    {
        return new self($error, $this->requests);
    }

    /** Throws an error that keeps the value as an argument of this call. */
    public static function throwWith(mixed $value): never
    {
        throw new RuntimeException('The app failed with a value of type '.get_debug_type($value).'.');
    }

    /** @return list<Throwable> */
    private function errors(): array
    {
        $errors = [];

        for ($each = $this->error; $each instanceof Throwable; $each = $each->getPrevious()) {
            $errors[] = $each;
        }

        return $errors;
    }

    /** The error the call ends with. The note is an argument of the app's own call. */
    private static function callFromApp(string $note, Closure $call): ?Throwable
    {
        try {
            $call($note);
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }

    /** Where the app's own call stands in the trace, or its end when it is not there. */
    private function appCall(Throwable $error): int
    {
        foreach ($error->getTrace() as $at => $frame) {
            if ($frame['function'] === 'callFromApp' && ($frame['class'] ?? null) === self::class) {
                return $at;
            }
        }

        return count($error->getTrace());
    }

    /** @return list<array<string, mixed>> the calls up to the outermost one into Prism */
    private function callsOfPrism(Throwable $error): array
    {
        $trace = $error->getTrace();
        $calls = array_keys(array_filter($trace, static fn (array $frame): bool => str_starts_with($frame['class'] ?? $frame['function'], 'Prism\Prism\\')));

        return $calls === [] ? [] : array_slice($trace, 0, max($calls) + 1);
    }

    /** @param array<string, string> $headers */
    private static function describe(Request $request, array $headers): string
    {
        $sent = $request->toPsrRequest();
        $path = preg_replace('#^/v1/#', '', $sent->getUri()->getPath());
        $lacks = array_keys(array_filter($headers, static fn (string $value, string $name): bool => ! in_array($value, $sent->getHeader($name), true), ARRAY_FILTER_USE_BOTH));

        return "{$sent->getMethod()} {$path}".($lacks === [] ? '' : ' without '.implode(', ', $lacks));
    }

    /**
     * Whether a made-up value is anywhere in this, at any depth: in the keys
     * and values of arrays, in objects, and in what a closure holds.
     */
    private function find(mixed $value): bool
    {
        $seen = new SplObjectStorage;
        $open = [$value];

        while ($open !== []) {
            $each = array_pop($open);

            if (is_string($each)) {
                foreach (self::VALUES as $madeUp) {
                    if (str_contains($each, $madeUp)) {
                        return true;
                    }
                }
            }

            if (is_object($each)) {
                $object = $each;
                $each = isset($seen[$object]) ? [] : $this->contentsOf($object);
                $seen[$object] = true;
            }

            if (is_array($each)) {
                array_push($open, ...array_keys($each), ...array_values($each));
            }
        }

        return false;
    }

    /**
     * Not opened are a value PHP itself keeps hidden, the app's container,
     * which reaches every setting, and the client factory of the tests.
     *
     * @return array<mixed>
     */
    private function contentsOf(object $object): array
    {
        if ($object instanceof SensitiveParameterValue || $object instanceof Container || $object instanceof Factory) {
            return [];
        }

        if ($object instanceof Closure) {
            $closure = new ReflectionFunction($object);

            return [$closure->getStaticVariables(), $closure->getClosureThis()];
        }

        return (array) $object;
    }
}
