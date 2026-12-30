<?php

declare(strict_types=1);

namespace Tests\Fixtures\ErrorTrace;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * The errors an app gets during one call, each looked at when the app gets it:
 * the same object can lose its arguments later.
 */
final class Seen
{
    /** @var list<string> where each error came, and its class */
    private static array $errors = [];

    /** @var list<string> what is wrong with them */
    private static array $faults = [];

    private static ?LogicException $own = null;

    private static ?Attempt $nothing = null;

    /**
     * Makes the call and gives what the app got.
     *
     * @param  Closure(): mixed  $call
     * @param  list<Closure>|null  $answers
     * @return array{list<string>, list<string>} the errors in their order, and the faults
     */
    public static function during(Closure $call, ?array $answers): array
    {
        self::$errors = self::$faults = [];
        self::$own = null;
        self::$nothing = Attempt::of(static fn (): null => null, []);

        $attempt = Attempt::of($call, $answers);

        if ($attempt->error instanceof Throwable) {
            self::see('left', $attempt->error);
        }

        return [self::$errors, self::$faults];
    }

    public static function see(string $where, Throwable $error): void
    {
        $name = $where.' '.class_basename($error);
        $attempt = self::$nothing?->about($error);
        self::$errors[] = $name;

        foreach ([
            'did not come through Prism' => ! $attempt?->cameThroughPrism(),
            'has arguments' => ! $attempt?->hasNoArguments(),
            'holds a value' => (bool) $attempt?->holdsValue(),
            'is another error than the app threw' => $error->getMessage() === self::$own?->getMessage()
                && ($error !== self::$own || $error->getCode() !== 7 || $error->getPrevious()?->getMessage() !== 'before it'),
        ] as $fault => $is) {
            if ($is) {
                self::$faults[] = "{$name}: {$fault}";
            }
        }
    }

    /** An error of the app's own code. */
    public static function fail(): never
    {
        throw self::$own = new LogicException('The app failed.', 7, new LogicException('before it'));
    }

    /** A middleware of the app around every client, which sees the errors that pass. */
    public static function watchClients(): void
    {
        Http::globalMiddleware(static fn (callable $handler): Closure => static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            try {
                $promise = $handler($request, $options);
            } catch (Throwable $error) {
                self::see('middleware', $error);

                throw $error;
            }

            return $promise->then(null, static function (Throwable $error): PromiseInterface {
                self::see('middleware', $error);

                return Create::rejectionFor($error);
            });
        });
    }

    /** @param array<string, mixed>|string $body */
    public static function answer(array|string $body, int $status = 200): Closure
    {
        return static fn (): mixed => Factory::response($body, $status);
    }
}
