<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Files\FileListResult;
use Tests\Fixtures\ErrorTrace\Attempt;
use Tests\Fixtures\ErrorTrace\FilesAndBatch;

// The errors of calls for files and batches carry no call arguments. A case
// counts only when its request went out with the key and the expected error came
// back, and the number of cases that count is fixed for each method.

beforeEach(function (): void {
    $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');
    FilesAndBatch::configure();
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
});

const ERROR_TRACE_CASES = [
    'openai' => [
        'upload' => 7, 'list files' => 6, 'getMetadata' => 7, 'delete' => 6, 'download' => 5,
        'create' => 9, 'create from a file' => 7, 'retrieve' => 7, 'list batches' => 6, 'getResults' => 9, 'cancel' => 7,
    ],
    'anthropic' => [
        'upload' => 7, 'list files' => 6, 'getMetadata' => 7, 'delete' => 6, 'download' => 5,
        'create' => 7, 'retrieve' => 7, 'list batches' => 6, 'getResults' => 5, 'cancel' => 7,
    ],
];

test('errors carry no call arguments', function (string $provider, string $method, int $expected): void {
    $counted = 0;
    $notCounted = $notClean = [];

    foreach (FilesAndBatch::cases($provider, $method) as $name => $case) {
        $attempt = Attempt::of($case['call'], $case['answers'], FilesAndBatch::HEADERS[$provider]);

        if ($attempt->counts($case['requests'], $case['errors'])) {
            $counted++;
        } else {
            $notCounted[$name] = [$attempt->requests, $attempt->error instanceof Throwable ? $attempt->error::class.': '.$attempt->error->getMessage() : null];
        }

        if (! $attempt->hasNoArguments() || $attempt->holdsValue()) {
            $notClean[] = $name;
        }
    }

    expect($notCounted)->toBe([])
        ->and($notClean)->toBe([])
        ->and($counted)->toBe($expected);
})->with(function (): Generator {
    foreach (ERROR_TRACE_CASES as $provider => $methods) {
        foreach ($methods as $method => $expected) {
            yield "{$provider}, {$method}" => [$provider, $method, $expected];
        }
    }
});

test('every call for files and batches has its number of cases', function (string $provider): void {
    expect(FilesAndBatch::methods($provider))->toEqualCanonicalizing(array_keys(ERROR_TRACE_CASES[$provider]));
})->with(['openai', 'anthropic']);

test('errors carry no call arguments when nothing answers at the address', function (string $provider, string $kind): void {
    // The library's own transport takes part here: no answer is faked.
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($server, false);
    fclose($server);
    FilesAndBatch::configure("http://{$address}/v1");

    $attempt = Attempt::of(fn () => FilesAndBatch::{$kind}($provider)->list(5), null, FilesAndBatch::HEADERS[$provider]);
    $path = ['files' => 'files', 'batch' => $provider === 'openai' ? 'batches' : 'messages/batches'][$kind];

    expect($attempt->counts(["GET {$path}"], [ConnectionException::class]))->toBeTrue()
        ->and($attempt->hasNoArguments())->toBeTrue()
        ->and($attempt->holdsValue())->toBeFalse();
})->with(['openai', 'anthropic'])->with(['files', 'batch']);

test('errors carry no call arguments after a retry', function (string $provider, string $answer): void {
    [$response, $errors] = FilesAndBatch::answer($answer);
    $previous = [];
    $retry = function (Throwable $error) use (&$previous): bool {
        $previous[] = $error->getPrevious();

        return true;
    };

    $attempt = Attempt::of(fn (): FileListResult => FilesAndBatch::files($provider)->withClientRetry(2, 0, $retry)->list(5), [$response, $response], FilesAndBatch::HEADERS[$provider]);

    expect($attempt->counts(['GET files', 'GET files'], $errors))->toBeTrue()
        ->and($attempt->hasNoArguments())->toBeTrue()
        ->and($attempt->holdsValue())->toBeFalse()
        ->and($previous)->not->toBe([]);

    // The library's error behind a failed connection.
    foreach ($answer === 'no connection' ? $previous : [] as $error) {
        expect($error)->toBeInstanceOf(Throwable::class)
            ->and($attempt->about($error)->counts(['GET files', 'GET files'], [$error::class]))->toBeTrue()
            ->and($attempt->about($error)->hasNoArguments())->toBeTrue()
            ->and($attempt->about($error)->holdsValue())->toBeFalse();
    }
})->with(['openai', 'anthropic'])->with(['no connection', 'status 500']);

test('a call that sends nothing does not count', function (string $kind): void {
    $attempt = Attempt::of(fn () => FilesAndBatch::{$kind}('groq')->list(5), []);

    expect($attempt->error)->toBeInstanceOf(PrismException::class)
        ->and($attempt->error->getMessage())->toContain('is not supported by')
        ->and($attempt->requests)->toBe([])
        ->and($attempt->counts(['GET files'], [PrismException::class]))->toBeFalse();
})->with(['files', 'batch']);

test('a value is found wherever an argument holds it', function (Closure $argument, bool $held): void {
    $value = $argument();
    $attempt = Attempt::of(fn () => Attempt::throwWith($value), []);

    expect($attempt->error)->toBeInstanceOf(RuntimeException::class)
        ->and($attempt->holdsValue())->toBe($held);
})->with([
    'a string' => [fn (): string => 'Bearer '.Attempt::KEY, true],
    'the key of an array' => [fn (): array => [Attempt::KEY => 1], true],
    'an array in forty others' => [fn (): array => array_reduce(range(1, 40), fn (array $inner): array => [$inner], [Attempt::KEY]), true],
    'a private property' => [fn (): Request => new Request('GET', Attempt::URL, ['X-Own' => Attempt::KEY]), true],
    'a variable of a closure' => [function (): Closure {
        $key = Attempt::KEY;

        return static fn (): string => $key;
    }, true],
    'the object a closure belongs to' => [fn (): Closure => (new class(Attempt::KEY)
    {
        public function __construct(private readonly string $key) {}

        public function closure(): Closure
        {
            return fn (): int => strlen($this->key);
        }
    })->closure(), true],
    'nothing' => [fn (): array => ['another value'], false],
]);

test('the key is found in the error of a client that Prism did not build', function (string $answer, string $class): void {
    [$response] = FilesAndBatch::answer($answer);
    $attempt = Attempt::of(
        fn () => Http::createPendingRequest()->withToken(Attempt::KEY)->throw()->get(Attempt::URL.'/files'),
        [$response],
        ['Authorization' => 'Bearer '.Attempt::KEY],
    );

    expect($attempt->requests)->toBe(['GET files'])
        ->and($attempt->error)->toBeInstanceOf($class)
        ->and($attempt->holdsValue())->toBeTrue();
})->with([
    'no connection' => ['no connection', ConnectionException::class],
    'status 401' => ['status 401', RequestException::class],
]);
