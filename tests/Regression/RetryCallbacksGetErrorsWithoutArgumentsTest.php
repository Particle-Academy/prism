<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Files\FileListResult;
use Prism\Prism\Streaming\StreamDeadline;
use Tests\Fixtures\ErrorTrace\Attempt;
use Tests\Fixtures\ErrorTrace\FilesAndBatch;

// The callbacks of withClientRetry(), the condition and a closure for the wait,
// get the client's own error, without call arguments in Prism's part of its trace.

beforeEach(function (): void {
    $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');
    FilesAndBatch::configure();
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
});

/** One list call with two attempts that both get this answer. */
function retryAttempt(string $provider, string $answer, Closure|int $sleep, ?Closure $when): Attempt
{
    [$response] = FilesAndBatch::answer($answer);

    return Attempt::of(
        fn (): FileListResult => FilesAndBatch::files($provider)->withClientRetry(2, $sleep, $when)->list(5),
        [$response, $response],
        FilesAndBatch::HEADERS[$provider],
    );
}

it('gives both callbacks an error without arguments', function (string $provider, string $answer, string $class): void {
    $conditions = $waits = [];
    $sleep = function (int $attempt, Throwable $error) use (&$waits): int {
        $waits[] = $error;

        return 0;
    };
    $when = function (Throwable $error) use (&$conditions): bool {
        $conditions[] = $error;

        return true;
    };

    $attempt = retryAttempt($provider, $answer, $sleep, $when);

    expect($attempt->requests)->toBe(['GET files', 'GET files'])
        ->and($conditions)->not->toBe([])
        ->and($waits)->toHaveCount(1);

    foreach ([...$conditions, ...$waits] as $error) {
        $classes = $error->getPrevious() instanceof Throwable ? [$class, $error->getPrevious()::class] : [$class];

        expect($classes)->toHaveCount($answer === 'no connection' ? 2 : 1)
            ->and($attempt->about($error)->counts(['GET files', 'GET files'], $classes))->toBeTrue()
            ->and($attempt->about($error)->hasNoArguments())->toBeTrue()
            ->and($attempt->about($error)->holdsValue())->toBeFalse();
    }
})->with(['openai', 'anthropic'])->with([
    'status 401' => ['status 401', RequestException::class],
    'status 500' => ['status 500', RequestException::class],
    'no connection' => ['no connection', ConnectionException::class],
]);

it('gives a closure for the wait an error without arguments when there is no condition', function (string $answer): void {
    $waits = [];
    $attempt = retryAttempt('openai', $answer, function (int $attempt, Throwable $error) use (&$waits): int {
        $waits[] = $error;

        return 0;
    }, null);

    expect($waits)->toHaveCount(1)
        ->and($attempt->about($waits[0])->hasNoArguments())->toBeTrue()
        ->and($attempt->about($waits[0])->holdsValue())->toBeFalse();
})->with(['status 500', 'no connection']);

it('keeps the response, the code and the message of the error', function (): void {
    $seen = null;
    retryAttempt('openai', 'status 401', 0, function (Throwable $error) use (&$seen): bool {
        $seen = $error;

        return false;
    });

    expect($seen)->toBeInstanceOf(RequestException::class)
        ->and($seen->response->status())->toBe(401)
        ->and($seen->response->json('error.message'))->toBe('no')
        ->and($seen->getCode())->toBe(401)
        ->and($seen->getMessage())->toContain('status code 401');

    retryAttempt('openai', 'no connection', 0, function (Throwable $error) use (&$seen): bool {
        $seen = $error;

        return false;
    });

    expect($seen)->toBeInstanceOf(ConnectionException::class)
        ->and($seen->getMessage())->toBe('cURL error 7: Failed to connect')
        ->and($seen->getPrevious()?->getMessage())->toBe('cURL error 7: Failed to connect');
});

it('sends no second request when the condition says no', function (string $answer): void {
    [, $errors] = FilesAndBatch::answer($answer);
    $attempt = retryAttempt('openai', $answer, 0, fn (): bool => false);

    expect($attempt->counts(['GET files'], $errors))->toBeTrue();
})->with(['status 500', 'no connection']);

it('lets an error of a callback through as it is', function (string $answer, string $callback): void {
    $own = new LogicException('the callback failed', 5);
    $throw = fn (): never => throw $own;
    $attempt = retryAttempt('openai', $answer, $callback === 'wait' ? $throw : 0, $callback === 'condition' ? $throw : null);

    expect($attempt->error)->toBe($own)
        ->and($attempt->requests)->toBe(['GET files']);
})->with(['status 500', 'no connection'])->with(['wait', 'condition']);

it('leaves numbers and lists of waits as they are', function (array $given, array|int $times, int $wait): void {
    $arguments = StreamDeadline::retryArguments($given);

    expect(array_keys($arguments))->toBe([0, 1, 2, 3])
        ->and($arguments[0])->toBe($times)
        ->and($arguments[1])->toBe($wait)
        ->and($arguments[3])->toBeTrue();
})->with([
    'a number' => [[3, 250], 3, 250],
    'no wait' => [[3], 3, 0],
    'a list of times' => [[[100, 200], 50], [100, 200], 50],
]);

it('returns what a closure for the wait returns', function (Closure $sleep, mixed $expected): void {
    $wait = StreamDeadline::retryArguments([2, $sleep])[1];

    expect($wait(3, new RuntimeException('failed')))->toBe($expected);
})->with([
    'with the attempt alone' => [fn (int $attempt): int => $attempt * 100, 300],
    'with the attempt and the error' => [fn (int $attempt, Throwable $error): int => $attempt + strlen($error->getMessage()), 9],
    'with no parameter' => [fn (): int => 40, 40],
]);
