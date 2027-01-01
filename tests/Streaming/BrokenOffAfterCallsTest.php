<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Support\StreamReadFailure;
use Psr\Http\Message\RequestInterface;

/*
 * Once a reply has ended with its calls, only usage can follow. A stream that
 * breaks off there has lost no call: each runs once. What the application
 * throws, or the deadline it set, still stops the run.
 */

const BROKEN_OFF_PROVIDERS = ['azure', 'azure v1', 'qwen', 'requesty', 'vertex', 'openai chat'];

/** Serves the Azure v1 stream from memory; it never opens a connection. */
class BrokenOffTransport
{
    public $context;

    /** @var list<array{string, Closure|null}> */
    public static array $replies = [];

    /** @var array{string, Closure|null} */
    private array $reply = ['', null];

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->reply = array_shift(self::$replies) ?? ['', null];

        return $path === 'https://offline.invalid/openai/v1/chat/completions';
    }

    public function stream_read(int $count): string
    {
        if ($this->reply[0] === '' && $this->reply[1] instanceof Closure) {
            return ($this->reply[1])();
        }

        $part = substr($this->reply[0], 0, $count);
        $this->reply[0] = substr($this->reply[0], $count);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->reply === ['', null];
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        return true;
    }

    public function stream_close(): void {}
}

function brokenOffChunk(string $provider, bool $call, ?string $finish, ?array $usage = null): string
{
    $function = ['name' => 'pay', 'arguments' => '{"to":"Bob"}'];
    $piece = $call
        ? ['content' => '', 'tool_calls' => [['index' => 0, 'id' => 'call00001', 'type' => 'function', 'function' => $function]]]
        : ['content' => $finish === null ? 'Done' : ''];
    $chunk = match ($provider) {
        'vertex' => ['candidates' => [['content' => ['role' => 'model', 'parts' => $call ? [['functionCall' => ['name' => 'pay', 'args' => ['to' => 'Bob']]]] : ($finish === null ? [['text' => 'Done']] : [])], ...($finish === null ? [] : ['finishReason' => 'STOP'])]]],
        'qwen' => ['output' => ['choices' => [['message' => $piece, 'finish_reason' => $finish ?? 'null']]]],
        default => ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $piece, 'finish_reason' => $finish]]],
    };

    if ($usage !== null) {
        $chunk += $provider === 'vertex'
            ? ['usageMetadata' => ['promptTokenCount' => $usage[0], 'candidatesTokenCount' => $usage[1]]]
            : ['usage' => ['prompt_tokens' => $usage[0], 'completion_tokens' => $usage[1], 'input_tokens' => $usage[0], 'output_tokens' => $usage[1], 'total_tokens' => array_sum($usage)]];
    }

    return 'data: '.json_encode($chunk)."\n\n";
}

/**
 * @param  Closure|null  $then  what the read after the last byte does; null ends the stream
 * @return array{ran: int, requests: int, text: string, errors: int, usage: array{int|null, int|null}|null, thrown: Throwable|null}
 */
function brokenOffRun(string $provider, string $first, ?Closure $then, bool $timedOut = false): array
{
    $name = ['azure v1' => 'azure', 'openai chat' => 'openai'][$provider] ?? $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.azure.url', $provider === 'azure v1' ? 'https://offline.invalid/openai/v1' : 'https://azure.test');
    config()->set('prism.providers.azure.deployment_name', 'd');
    config()->set('prism.providers.azure.api_version', $provider === 'azure v1' ? 'v1' : '2024-10-21');

    $second = brokenOffChunk($provider, false, null).brokenOffChunk($provider, false, 'stop', [20, 7]);
    $requests = 0;
    BrokenOffTransport::$replies = [[$first, $then], [$second, null]];
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function () use (&$requests, $first, $second, $then, $timedOut): PromiseInterface {
        $body = Utils::streamFor($requests++ === 0 ? $first : $second);

        if ($requests === 1 && $then instanceof Closure) {
            $source = $body;
            $body = FnStream::decorate($source, [
                'read' => fn (int $length): string => $source->tell() < $source->getSize() ? $source->read($length) : $then(),
                'eof' => fn (): bool => false,
                'getMetadata' => fn (?string $key = null): mixed => $key === 'timed_out' ? $timedOut && $source->tell() >= $source->getSize() : null,
            ]);
        }

        return Create::promiseFor(new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $body));
    });
    $ran = 0;
    $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
        $ran++;

        return 'PAID';
    });

    if ($provider === 'azure v1') {
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', BrokenOffTransport::class);
    }

    $events = collect();
    $thrown = null;

    try {
        foreach (Prism::text()->using($name, 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->asStream() as $event) {
            $events->push($event);
        }
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        if ($provider === 'azure v1') {
            stream_wrapper_restore('https');
            $requests = 2 - count(BrokenOffTransport::$replies);
        }
    }

    $end = $events->whereInstanceOf(StreamEndEvent::class)->first();

    return [
        'ran' => $ran,
        'requests' => $requests,
        'text' => $events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->implode(''),
        'errors' => $events->whereInstanceOf(ErrorEvent::class)->count(),
        'usage' => $end === null ? null : [$end->usage?->promptTokens, $end->usage?->completionTokens],
        'thrown' => $thrown,
    ];
}

/** @param  array{int, int}|null  $usage */
function brokenOffReply(string $provider, string $finish, bool $beside, ?array $usage = null): string
{
    return $beside
        ? brokenOffChunk($provider, true, $finish, $usage)
        : brokenOffChunk($provider, true, null).brokenOffChunk($provider, false, $finish, $usage);
}

function brokenOffThrows(Throwable $exception): Closure
{
    return fn (): string => throw $exception;
}

dataset('reads that fail', [
    'a failed read' => fn (): Throwable => new RuntimeException('Unable to read from stream'),
    'a failed read that says why' => fn (): Throwable => new RuntimeException('Unable to read from stream', 0, new ErrorException('fread(): SSL: Connection reset by peer')),
    'a warning of fread' => fn (): Throwable => new ErrorException('fread(): SSL: Connection reset by peer'),
    // Newer versions of Guzzle only.
    ...class_exists(TimeoutException::class) ? ['a read that timed out' => fn (): Throwable => new TimeoutException('Unable to read from stream: timed out')] : [],
    'a lost connection' => fn (): Throwable => new ConnectException('gone', new PsrRequest('POST', 'https://offline.invalid')),
]);

dataset('ends with a call', [
    'tool_calls beside the call' => ['tool_calls', true],
    'tool_calls in a chunk of its own' => ['tool_calls', false],
    'stop beside the call' => ['stop', true],
    'stop in a chunk of its own' => ['stop', false],
]);

it('runs the calls once when the stream breaks off after they are complete', function (string $provider, string $finish, bool $beside, Throwable $failure): void {
    $run = brokenOffRun($provider, brokenOffReply($provider, $finish, $beside), brokenOffThrows($failure));

    expect($run)->toBe(['ran' => 1, 'requests' => 2, 'text' => 'Done', 'errors' => 0, 'usage' => [20, 7], 'thrown' => null]);

    $run = brokenOffRun($provider, brokenOffReply($provider, $finish, $beside, [10, 5]), brokenOffThrows($failure));

    expect($run)->toBe(['ran' => 1, 'requests' => 2, 'text' => 'Done', 'errors' => 0, 'usage' => [30, 12], 'thrown' => null]);
})->with(BROKEN_OFF_PROVIDERS)->with('ends with a call')->with('reads that fail');

it('runs the calls once when a chunk after them cannot be read', function (string $provider, string $finish, bool $beside, string $chunk): void {
    $run = brokenOffRun($provider, brokenOffReply($provider, $finish, $beside, [10, 5]).$chunk, null);

    expect($run)->toBe(['ran' => 1, 'requests' => 2, 'text' => 'Done', 'errors' => 0, 'usage' => [30, 12], 'thrown' => null]);
})->with(BROKEN_OFF_PROVIDERS)->with('ends with a call')->with(['not JSON' => "data: {broken\n\n", 'cut off' => 'data: {"usage":{"prompt_to']);

it('runs the calls once when the stream is silent for a whole read timeout', function (string $provider, string $finish, bool $beside): void {
    $run = brokenOffRun($provider, brokenOffReply($provider, $finish, $beside, [10, 5]), fn (): string => '', true);

    expect($run)->toBe(['ran' => 1, 'requests' => 2, 'text' => 'Done', 'errors' => 0, 'usage' => [30, 12], 'thrown' => null]);
})->with(BROKEN_OFF_PROVIDERS)->with('ends with a call');

it('reads on after an empty read that did not time out', function (string $provider): void {
    $reads = ['', ...str_split(brokenOffChunk($provider, false, 'stop', [10, 5]))];
    $run = brokenOffRun($provider, brokenOffReply($provider, 'stop', true), function () use (&$reads): string {
        return array_shift($reads) ?? throw new RuntimeException('Unable to read from stream');
    });

    expect($run)->toBe(['ran' => 1, 'requests' => 2, 'text' => 'Done', 'errors' => 0, 'usage' => [30, 12], 'thrown' => null]);
})->with(['azure', 'qwen', 'requesty', 'vertex', 'openai chat']);

it('runs no call when the application or its deadline stops the run after they are complete', function (string $provider, string $finish, bool $beside, Throwable $exception): void {
    $run = brokenOffRun($provider, brokenOffReply($provider, $finish, $beside, [10, 5]), brokenOffThrows($exception));

    expect([$run['ran'], $run['requests'], $run['thrown']])->toBe([0, 1, $exception]);
})->with(BROKEN_OFF_PROVIDERS)->with('ends with a call')->with([
    'an exception of the application' => fn (): Throwable => new DomainException('stop'),
    'a plain RuntimeException' => fn (): Throwable => new RuntimeException('stop'),
    'a plain ErrorException' => fn (): Throwable => new ErrorException('stop'),
    'a plain JsonException' => fn (): Throwable => new JsonException('Syntax error'),
    'one of its own kind' => fn (): Throwable => new class('stop') extends RuntimeException {},
    'one a failed read holds' => fn (): Throwable => new RuntimeException('Unable to read from stream', 0, new DomainException('stop')),
    'one of Prism' => fn (): Throwable => new PrismException('stop'),
    'a wrong type' => fn (): Throwable => new TypeError('stop'),
    'the deadline' => fn (): Throwable => new PrismStreamDeadlineExceededException(1.0, 1.5),
]);

it('runs no call when a progress callback stops the run after they are complete', function (string $provider, Closure $exception): void {
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-progress-'.bin2hex(random_bytes(6));
    mkdir($folder);
    $first = brokenOffReply($provider, 'tool_calls', true, [10, 5]);
    file_put_contents($folder.'/first.txt', $first);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $server = proc_open([PHP_BINARY, __DIR__.'/../Fixtures/reply-then-pings-server.php', $folder], [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);

    try {
        for ($until = microtime(true) + 10; ! is_file($folder.'/ready.txt') && microtime(true) < $until;) {
            usleep(20_000);
        }

        $address = new Uri((string) file_get_contents($folder.'/ready.txt'));
        expect($address->getHost())->toBe('127.0.0.1');
        $name = ['openai chat' => 'openai'][$provider] ?? $provider;
        config()->set("prism.providers.{$name}.api_key", 'k');
        config()->set('prism.providers.openai.api_format', 'chat_completions');
        config()->set('prism.providers.vertex.project_id', 'p');
        config()->set('prism.providers.vertex.access_token', 't');
        config()->set('prism.providers.azure.url', 'https://azure.test');
        config()->set('prism.providers.azure.deployment_name', 'd');
        config()->set('prism.providers.azure.api_version', '2024-10-21');
        Http::swap(new Factory);
        $requests = 0;
        // Every request goes to the local server, whatever address it has.
        Http::globalRequestMiddleware(function (RequestInterface $request) use ($address, &$requests): RequestInterface {
            $requests++;

            return $request->withUri($address);
        });
        $ran = 0;
        $tool = Tool::as('pay')->for('t')->withStringParameter('to', 't')->using(function (string $to) use (&$ran): string {
            $ran++;

            return 'PAID';
        });
        $stop = $exception();
        $thrown = null;

        try {
            iterator_to_array(Prism::text()->using($name, 'm')->withTools([$tool])->withMaxSteps(3)->withPrompt('go')->withClientOptions([
                'timeout' => 10,
                // Stops the run once more than the complete reply has arrived.
                'progress' => fn (int $total, int $arrived): mixed => $arrived > strlen($first) ? throw $stop : null,
            ])->asStream(), false);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        expect([$ran, $requests])->toBe([0, 1])
            ->and($thrown === $stop || $thrown?->getPrevious() === $stop)->toBeTrue();
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map(unlink(...), glob($folder.'/*.txt') ?: []);
        rmdir($folder);
    }
})->with(['azure', 'qwen', 'requesty', 'vertex', 'openai chat'])->with([
    'RuntimeException' => [fn (): Throwable => new RuntimeException('stop')],
    'ErrorException' => [fn (): Throwable => new ErrorException('stop')],
]);

it('throws a failed read after an error that ended the reply', function (string $provider, Throwable $failure): void {
    $run = brokenOffRun($provider, brokenOffReply($provider, 'stop', false).'data: {"error":{"message":"overloaded","type":"t"}}'."\n\n", brokenOffThrows($failure));

    expect([$run['ran'], $run['requests'], $run['errors'], $run['thrown']])->toBe([0, 1, 1, $failure]);
})->with(['azure', 'azure v1', 'qwen', 'vertex'])->with('reads that fail');

it('runs no call when the stream breaks off before the reply has ended', function (string $provider, Throwable $failure): void {
    $run = brokenOffRun($provider, brokenOffChunk($provider, true, null), brokenOffThrows($failure));

    expect([$run['ran'], $run['requests']])->toBe([0, 1])
        ->and($run['thrown'])->toBeInstanceOf(Throwable::class);
})->with(BROKEN_OFF_PROVIDERS)->with('reads that fail');

it('runs no call when a chunk before the end of the reply cannot be read', function (string $provider): void {
    $run = brokenOffRun($provider, brokenOffChunk($provider, true, null)."data: {broken\n\n".brokenOffChunk($provider, false, 'tool_calls'), null);

    expect([$run['ran'], $run['requests'], $run['thrown']?->getMessage()])->toBe([0, 1, 'Could not decode stream from '.(['azure v1' => 'Azure', 'openai chat' => 'OpenAI'][$provider] ?? ucfirst($provider))]);
})->with(BROKEN_OFF_PROVIDERS);

it('tells a failed read from an exception of the application by its text', function (Closure $exception, bool $failed): void {
    expect(StreamReadFailure::is($exception()))->toBe($failed);
})->with([
    'contents that cannot be read' => [fn (): Throwable => new RuntimeException('Unable to read stream contents'), true],
    'contents that cannot be read, and why' => [fn (): Throwable => new RuntimeException('Unable to read stream contents: stream_get_contents(): SSL: Connection reset by peer'), true],
    'a stream that was closed' => [fn (): Throwable => new RuntimeException('Stream is detached'), true],
    'a warning of fgets' => [fn (): Throwable => new ErrorException('fgets(): SSL: Connection reset by peer'), true],
    'a warning of feof' => [fn (): Throwable => new ErrorException('feof(): SSL: Connection reset by peer'), true],
    'a warning of a stream function' => [fn (): Throwable => new ErrorException('stream_get_contents(): SSL: Connection reset by peer'), true],
    'a silent stream' => [fn (): Throwable => new RuntimeException('The stream sent nothing for a whole read timeout.'), true],
    'a chunk that is not JSON' => [fn (): Throwable => new PrismStreamDecodeException('X', new JsonException('Syntax error')), true],
    'a chunk in no form Prism reads' => [fn (): Throwable => PrismStreamDecodeException::unreadablePiece('X'), true],
    'one that names a failed read later' => [fn (): Throwable => new RuntimeException('stop: Unable to read from stream'), false],
    'one that starts like a failed read' => [fn (): Throwable => new RuntimeException('Unable to read from streaming user'), false],
    'one that names fread later' => [fn (): Throwable => new ErrorException('stop: fread(): failed'), false],
    'one that holds a failed read' => [fn (): Throwable => new RuntimeException('stop', 0, new RuntimeException('Unable to read from stream')), false],
    'a plain one a failed read holds' => [fn (): Throwable => new RuntimeException('Unable to read from stream', 0, new RuntimeException('stop')), false],
    'a JsonException a failed read holds' => [fn (): Throwable => new RuntimeException('Unable to read from stream', 0, new JsonException('Syntax error')), false],
    'a chunk reader that holds one of the application' => [fn (): Throwable => new PrismStreamDecodeException('X', new RuntimeException('stop')), false],
]);
