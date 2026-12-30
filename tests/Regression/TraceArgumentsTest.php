<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\ToolFailure\Caller;

// An error that leaves Prism has no arguments in the part of its stack trace
// that Prism made. The part before that is the app's and stays as it is.

const TRACE_KEY = 'trace-key-3b1f';

beforeEach(function (): void {
    $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');

    foreach (['openai', 'anthropic', 'gemini', 'groq'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", TRACE_KEY);
        config()->set("prism.providers.{$provider}.url", 'https://provider.test/v1');
    }
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
});

/** Whether a value holds the key, in its arrays and objects too. */
function traceHoldsKey(mixed $value, SplObjectStorage $seen = new SplObjectStorage): bool
{
    if (is_string($value)) {
        return str_contains($value, TRACE_KEY);
    }

    if (is_object($value)) {
        if ($value instanceof Closure || $value instanceof SensitiveParameterValue || isset($seen[$value])) {
            return false;
        }

        $seen[$value] = true;
        $value = (array) $value;
    }

    foreach (is_array($value) ? $value : [] as $one) {
        if (traceHoldsKey($one, $seen)) {
            return true;
        }
    }

    return false;
}

/** @return array<int, array<string, mixed>> the calls of a trace up to the outermost one into Prism */
function traceOfPrism(Throwable $error): array
{
    $calls = array_keys(array_filter($error->getTrace(), fn (array $frame): bool => str_starts_with($frame['class'] ?? $frame['function'], 'Prism\Prism\\')));

    return $calls === [] ? [] : array_slice($error->getTrace(), 0, max($calls) + 1);
}

/** What the closure throws. The note is an argument of the app, before Prism is called. */
function traceCaught(string $note, Closure $do): ?Throwable
{
    try {
        $result = $do();

        if ($result instanceof Generator) {
            iterator_to_array($result, false);
        }
    } catch (Throwable $error) {
        return $error;
    }

    return null;
}

function traceExpectClean(?Throwable $error, bool $calledByApp = true): void
{
    expect($error)->toBeInstanceOf(Throwable::class)
        ->and(ini_get('zend.exception_ignore_args'))->toBe('0')
        ->and(traceOfPrism($error))->not->toBe([]);

    for ($each = $error; $each instanceof Throwable; $each = $each->getPrevious()) {
        expect(array_column(traceOfPrism($each), 'args'))->toBe([]);

        $app = array_values(array_filter($each->getTrace(), fn (array $frame): bool => $frame['function'] === 'traceCaught'));

        if ($calledByApp) {
            expect($app[0]['args'][0] ?? null)->toBe('a note of the app');
        }
    }
}

/** @param array<string, string> $headers */
function traceAsk(string $provider, string $kind, array $headers = []): mixed
{
    $request = Prism::text()->using($provider, 'm')->withPrompt('go')->withClientOptions($headers === [] ? [] : ['headers' => $headers]);

    return $kind === 'stream' ? $request->asStream() : $request->asText();
}

it('leaves no argument of Prism in the trace of an error', function (string $provider, array $headers, string $kind, Closure $answer, string $class): void {
    Http::fake(['*' => $answer()]);

    $error = traceCaught('a note of the app', fn (): mixed => traceAsk($provider, $kind, $headers));

    expect($error)->toBeInstanceOf($class);
    traceExpectClean($error);
})->with([
    'bearer token' => ['openai', []],
    'x-api-key' => ['anthropic', []],
    'x-goog-api-key' => ['gemini', []],
    'a header of the client options' => ['groq', ['X-Own' => TRACE_KEY]],
])->with(['text', 'stream'])->with([
    'no connection' => [fn () => Http::failedConnection('cURL error 7: Failed to connect'), ConnectionException::class],
    'a redirect to another origin' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.test/']), PrismUrlRefused::class],
    'a redirect to no url' => [fn () => Http::response('', 302, ['Location' => 'http://:80']), PrismUrlRefused::class],
    'an error status' => [fn () => Http::response(['error' => ['message' => 'no', 'type' => 'x']], 401), PrismException::class],
]);

it('leaves no argument in the trace of a stream that breaks', function (): void {
    Http::fake(['*' => Http::response("data: {broken\n\n", 200, ['Content-Type' => 'text/event-stream'])]);

    $error = traceCaught('a note of the app', fn (): mixed => traceAsk('openai', 'stream'));

    expect($error)->toBeInstanceOf(PrismStreamDecodeException::class);
    traceExpectClean($error);
});

it('leaves no argument in the trace of the library error a retry callback gets', function (): void {
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);
    $seen = null;

    // Built outside the arrow function, which would keep a copy of $seen.
    $request = Prism::text()->using('openai', 'm')->withPrompt('go')->withClientRetry(2, 0, function (Throwable $error) use (&$seen): bool {
        $seen = $error->getPrevious();

        return false;
    });

    traceCaught('a note of the app', fn (): mixed => $request->asText());

    traceExpectClean($seen);
});

it('leaves no argument in the trace when a request is made in a fiber', function (): void {
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);
    $fiber = new Fiber(fn (): ?Throwable => traceCaught('a note of the app', fn (): mixed => traceAsk('openai', 'text')));
    $fiber->start();

    traceExpectClean($fiber->getReturn());
});

it('leaves no argument in the trace when listing models fails', function (): void {
    Http::fake(['other.test' => Http::response()]);

    traceExpectClean(traceCaught('a note of the app', fn (): mixed => Prism::provider('openai')->listModels()));
});

it('leaves no argument in the trace of a guarded fetch', function (string $address): void {
    app()->instance(HostResolver::class, new class($address) implements HostResolver
    {
        public function __construct(private readonly string $address) {}

        public function resolve(string $host): array
        {
            return [$this->address];
        }
    });
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);
    $image = Image::fromUrl('https://user:'.TRACE_KEY.'@public.test/a.png');

    traceExpectClean(traceCaught('a note of the app', fn (): Image => $image->fetchPublicUrlContent()));
})->with(['refused' => '10.0.0.1', 'no connection' => '93.184.216.34']);

it('cleans the error of a tool up to the outermost call into Prism and keeps the error as it is', function (): void {
    $call = ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{}']];
    $reply = fn (array $message, string $reason): array => [
        'id' => '1', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', ...$message], 'finish_reason' => $reason]],
    ];
    // The tool asks another model, and that request fails.
    Http::fakeSequence()
        ->push($reply(['content' => '', 'tool_calls' => [$call]], 'tool_calls'))
        ->pushFailedConnection('cURL error 7: Failed to connect')
        ->push($reply(['content' => 'done'], 'stop'));
    $thrown = null;
    $seen = null;
    $tool = (new Tool)->as('look')->for('Looks')
        ->using(function () use (&$thrown): string {
            $inner = traceCaught('a note of the tool', fn (): mixed => traceAsk('openai', 'text'));
            $thrown = new LogicException('the tool failed', 7, $inner);

            throw $thrown;
        })
        ->failed(function (Throwable $error) use (&$seen): string {
            $seen = $error;

            return 'failed';
        });

    $outer = null;
    $run = function () use ($tool, &$outer, &$seen): never {
        $outer = Prism::text()->using('groq', 'm')->withPrompt('go')->withTools([$tool])->withMaxSteps(2)->asText();

        throw $seen;
    };
    $error = traceCaught('a note of the app', $run);

    expect($outer->text)->toBe('done')
        ->and($error)->toBe($thrown)
        ->and([$error->getMessage(), $error->getCode(), $error->getFile()])->toBe(['the tool failed', 7, __FILE__])
        ->and($error->getPrevious())->toBeInstanceOf(ConnectionException::class)
        ->and(array_column(traceOfPrism($error), 'function'))->toContain('handle', 'asText')
        ->and(array_column(traceOfPrism($error->getPrevious()), 'args'))->toBe([])
        ->and(array_column(traceOfPrism($error), 'args'))->toBe([]);

    $notes = array_values(array_filter($error->getTrace(), fn (array $frame): bool => $frame['function'] === 'traceCaught'));
    expect($notes[0]['args'][0])->toBe('a note of the app');
});

it('reports the error of a tool in another process without the arguments of Prism', function (): void {
    Exceptions::fake();
    $tool = (new Tool)->as('probe')->for('Fails')->withStringParameter('query', 'Query')->withoutErrorHandling()->concurrent()
        ->using(fn (string $query) => throw new RuntimeException('the tool failed'));

    // What runs in the other process.
    (new ReflectionMethod(Caller::class, 'executeConcurrentToolCall'))->invoke(null, [$tool], new ToolCall('c', 'probe', ['query' => TRACE_KEY]), 'message', true);

    Exceptions::assertReported(function (RuntimeException $error): bool {
        traceExpectClean($error, calledByApp: false);

        return true;
    });
});

it('leaves an error as it is when nothing in it is from Prism', function (): void {
    $error = traceCaught('a note of the app', fn () => throw new RuntimeException('the app failed'));
    $trace = $error->getTrace();

    expect(TraceArguments::remove($error))->toBe($error)
        ->and(count($error->getTrace()))->toBe(count($trace))
        ->and($error->getTrace()[1]['args'][0])->toBe('a note of the app');
});

it('ends when the errors before an error go round in a circle', function (): void {
    $first = new RuntimeException('first');
    $second = new Error('second', 0, $first);
    (new ReflectionProperty(Exception::class, 'previous'))->setValue($first, $second);

    expect(TraceArguments::remove($second))->toBe($second);

    // PHP would follow the circle when it frees the errors.
    (new ReflectionProperty(Exception::class, 'previous'))->setValue($first, null);
});

it('would find the key in the trace of a client that Prism did not build', function (): void {
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

    $error = traceCaught('a note of the app', fn () => Http::createPendingRequest()->withToken(TRACE_KEY)->post('https://provider.test/v1'));
    $inner = $error->getPrevious()->getTrace();
    $app = array_search('traceCaught', array_column($inner, 'function'), true);

    expect(traceHoldsKey(array_column(array_slice($inner, 0, $app), 'args')))->toBeTrue();
});

it('has no request that calls a provider without cleaning its errors', function (): void {
    $files = glob(dirname(__DIR__, 2).'/src/*/PendingRequest.php');
    $calls = $bare = 0;

    foreach ($files as $file) {
        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            if (preg_match('/provider->(?!stream\(|markRequestFormat\()\w+\(/', $line) === 1) {
                $calls++;
                $bare += preg_match('/(ConnectionErrors::replaceFrom|TraceArguments::fromThrown)\(/', $line) === 1 ? 0 : 1;
            }
        }
    }

    expect($calls)->toBeGreaterThanOrEqual(40)->and($bare)->toBe(0);
});
