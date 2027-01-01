<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\Support\PublicUrl;
use Prism\Prism\ValueObjects\Media\Image;

/**
 * @param  array<string, array<int, string>>  $hosts
 */
function resolveHostsAs(array $hosts): void
{
    app()->instance(HostResolver::class, new class($hosts) implements HostResolver
    {
        public function __construct(private readonly array $hosts) {}

        #[Override]
        public function resolve(string $host): array
        {
            return $this->hosts[$host] ?? [];
        }
    });
}

function refusalCode(Closure $fetch): ?string
{
    try {
        $fetch();
    } catch (PrismUrlRefused $e) {
        return $e->code();
    }

    return null;
}

beforeEach(function (): void {
    resolveHostsAs(['example.com' => ['93.184.216.34'], 'internal.example.com' => ['93.184.216.34', '10.0.0.5']]);
});

it('fetches the content of a public url', function (): void {
    Http::fake(['https://example.com/a.png' => Http::response(file_get_contents('tests/Fixtures/diamond.png'))])->preventStrayRequests();

    $image = Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent();

    expect($image->rawContent())->toBe(file_get_contents('tests/Fixtures/diamond.png'))
        ->and($image->mimeType())->toBe('image/png');
});

it('refuses a url before requesting it', function (string $url, string $code): void {
    Http::fake();

    expect(refusalCode(fn (): Image => Image::fromUrl($url)->fetchPublicUrlContent()))->toBe($code);

    Http::assertNothingSent();
})->with([
    'another scheme' => ['ftp://example.com/a.png', 'scheme_not_allowed'],
    'no scheme' => ['//example.com/a.png', 'scheme_not_allowed'],
    'a private address' => ['http://10.0.0.5/a.png', 'private_address_refused'],
    'a private IPv6 address' => ['http://[fd00::1]/a.png', 'private_address_refused'],
    'a host with one private address' => ['http://internal.example.com/a.png', 'private_address_refused'],
    'an unknown host' => ['http://unknown.example.com/a.png', 'host_did_not_resolve'],
    'an escaped host' => ['http://example%2ecom/a.png', 'private_address_refused'],
    'a host with a backslash' => ['http://example.com'.chr(92).'a/a.png', 'private_address_refused'],
    'a backslash before the host' => ['http://user'.chr(92).'@example.com/a.png', 'private_address_refused'],
    'a host that is not ASCII' => ['http://exämple.com/a.png', 'private_address_refused'],
]);

it('reads every notation of an IPv4 address', function (string $host, ?string $code): void {
    Http::fake(['*' => Http::response('content')]);

    expect(refusalCode(fn (): Image => Image::fromUrl("http://{$host}/a.png")->fetchPublicUrlContent()))->toBe($code);
})->with([
    'hexadecimal' => ['0x7f000001', 'private_address_refused'],
    'hexadecimal part' => ['0x7f.0.0.1', 'private_address_refused'],
    'decimal' => ['2130706433', 'private_address_refused'],
    'octal part' => ['0177.0.0.1', 'private_address_refused'],
    'two parts' => ['127.1', 'private_address_refused'],
    'trailing dot' => ['127.0.0.1.', 'private_address_refused'],
    'too many parts' => ['1.2.3.4.5', 'private_address_refused'],
    'too large' => ['4294967296', 'private_address_refused'],
    'public, hexadecimal' => ['0x5db8d822', null],
    'public, two parts' => ['93.12113954', null],
]);

it('knows which addresses are public', function (string $address, bool $public): void {
    expect(PublicUrl::isPublicAddress($address))->toBe($public);
})->with([
    ['8.8.8.8', true],
    ['172.15.0.1', true],
    ['172.16.0.1', false],
    ['172.32.0.1', true],
    ['0.0.0.0', false],
    ['10.0.0.1', false],
    ['100.64.0.1', false],
    ['127.0.0.1', false],
    ['169.254.1.1', false],
    ['192.0.0.1', false],
    ['192.0.2.1', false],
    ['192.168.1.1', false],
    ['198.19.0.1', false],
    ['198.51.100.1', false],
    ['203.0.113.1', false],
    ['224.0.0.1', false],
    ['255.255.255.255', false],
    ['2606:4700:4700::1111', true],
    ['::1', false],
    ['fe80::1', false],
    ['fc00::1', false],
    ['ff02::1', false],
    ['2001:db8::1', false],
    ['3fff::1', false],
    ['2001:0:4136:e378:8000:63bf:3fff:fdd2', false],
    ['::ffff:10.0.0.5', false],
    ['::ffff:0:10.0.0.5', false],
    ['64:ff9b::8.8.8.8', true],
    ['64:ff9b::10.0.0.5', false],
    ['64:ff9b:1::8.8.8.8', false],
    ['2002:808:808::1', true],
    ['2002:a00:5::1', false],
    ['2606:4700::5efe:8.8.8.8', true],
    ['2606:4700::5efe:10.0.0.5', false],
    ['2002:808:808::200:5efe:10.0.0.5', false],
    ['not an address', false],
]);

it('follows redirects between public urls', function (string $location, string $target): void {
    Http::fake([
        'https://example.com/files/a.png' => Http::response('', 302, ['Location' => $location]),
        $target => Http::response('content'),
    ])->preventStrayRequests();

    expect(Image::fromUrl('https://example.com/files/a.png')->fetchPublicUrlContent()->rawContent())->toBe('content');
})->with([
    'absolute' => ['https://example.com/b.png', 'https://example.com/b.png'],
    'from the root' => ['/b.png', 'https://example.com/b.png'],
    'relative' => ['b.png', 'https://example.com/files/b.png'],
    'without a scheme' => ['//example.com/b.png', 'https://example.com/b.png'],
]);

it('refuses a redirect to a url that is not public', function (string $location): void {
    Http::fake([
        'https://example.com/*' => Http::response('', 302, ['Location' => $location]),
        '*' => Http::response('content'),
    ]);

    expect(refusalCode(fn (): Image => Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent()))->toBe('redirect_refused');

    Http::assertSentCount(1);
})->with([
    'a private address' => ['http://10.0.0.5/a.png'],
    'a host with one private address' => ['//internal.example.com/a.png'],
    'another scheme' => ['ftp://example.com/a.png'],
    'not a url' => ['http://:80'],
]);

it('limits the number of redirects', function (): void {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/a.png'])]);

    expect(refusalCode(fn (): Image => Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent(maxRedirects: 2)))
        ->toBe('too_many_redirects');

    Http::assertSentCount(3);
});

it('limits the size of the content', function (int $maxBytes, ?string $code): void {
    Http::fake(['*' => Http::response('12345')]);

    expect(refusalCode(fn (): Image => Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent(maxBytes: $maxBytes)))
        ->toBe($code);
})->with([
    'at the limit' => [5, null],
    'over the limit' => [4, 'media_too_large'],
    'far over the limit' => [1, 'media_too_large'],
]);

/**
 * Runs PHP code that starts a server and prints its address, and gives that
 * address to the callback.
 *
 * @param  array<int, string>  $arguments
 */
function withRealServer(string $script, array $arguments, Closure $request): void
{
    Http::allowStrayRequests();

    $server = proc_open([PHP_BINARY, '-r', $script, '--', ...$arguments], [1 => ['pipe', 'w']], $pipes);

    try {
        $request(trim((string) fgets($pipes[1])));
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

/**
 * @param  array<int, string>  $addresses
 */
function requestBounded(string $url, array $addresses, int $maxBytes = 100000, float $seconds = 8.0): Response
{
    return (new class extends Image
    {
        public function request(mixed ...$arguments): Response
        {
            return $this->requestBounded(...$arguments);
        }
    })->request($url, $addresses, $maxBytes, $seconds);
}

it('stops a real download at a limit', function (string $body, int $maxBytes, float $seconds, string $message): void {
    $script = <<<'SERVER'
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo stream_socket_get_name($server, false), PHP_EOL;
    $client = stream_socket_accept($server, 10);
    fread($client, 8192);
    fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n");
    $end = microtime(true) + 10;
    while (microtime(true) < $end && @fwrite($client, $argv[1])) {
        strlen($argv[1]) === 1 && usleep(100000);
    }
    SERVER;

    withRealServer($script, [$body], function (string $address) use ($maxBytes, $seconds, $message): void {
        $started = microtime(true);

        expect(fn (): Response => requestBounded("http://{$address}/a.png?key=secret", ['127.0.0.1'], $maxBytes, $seconds))
            ->toThrow(function (PrismException $e) use ($message): void {
                expect($e->getMessage())->toBe($message)->and($e->getPrevious())->toBeNull();
            });
        expect(microtime(true) - $started)->toBeLessThan(5);
    });
})->with([
    'size' => [str_repeat('x', 1000), 100000, 8.0, 'The media is larger than 100000 bytes.'],
    'time' => ['x', 100000, 1.0, 'The media URL could not be fetched.'],
]);

it('connects to the checked address and not to what the name resolves to', function (string $host): void {
    // Two servers on one port. The name resolves to the second one.
    $script = <<<'SERVER'
    $checked = stream_socket_server('tcp://127.0.0.2:0');
    $port = explode(':', stream_socket_get_name($checked, false))[1];
    $resolved = stream_socket_server("tcp://127.0.0.1:{$port}");
    echo $port, PHP_EOL;
    $servers = [$checked, $resolved];
    $write = $except = null;
    stream_select($servers, $write, $except, 10);
    $client = stream_socket_accept(reset($servers));
    fread($client, 8192);
    fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n".explode(':', stream_socket_get_name($client, false))[0]);
    SERVER;

    withRealServer($script, [], function (string $port) use ($host): void {
        expect(requestBounded("http://{$host}:{$port}/a.png", ['127.0.0.2'])->body())->toBe('127.0.0.2');
    });
})->with(['localhost', 'LocalHost', 'localhost.']);

it('gives curl the checked addresses of every host it requests', function (): void {
    resolveHostsAs([
        'example.com' => ['93.184.216.34', '2606:4700:4700::1111'],
        'other.example.com' => ['93.184.216.35'],
    ]);
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent[$request->url()] = $options['curl'][CURLOPT_RESOLVE];

        return match ($request->url()) {
            'https://example.com/a.png' => Http::response('', 302, ['Location' => 'http://other.example.com/b.png']),
            'http://other.example.com/b.png' => Http::response('', 302, ['Location' => 'http://other.example.com:8080/c.png']),
            'http://other.example.com:8080/c.png' => Http::response('', 302, ['Location' => 'http://93.184.216.36/d.png']),
            default => Http::response('content'),
        };
    });

    Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent();

    expect($sent)->toBe([
        'https://example.com/a.png' => [
            'example.com:443:93.184.216.34,[2606:4700:4700::1111]',
            'example.com.:443:93.184.216.34,[2606:4700:4700::1111]',
        ],
        'http://other.example.com/b.png' => ['other.example.com:80:93.184.216.35', 'other.example.com.:80:93.184.216.35'],
        'http://other.example.com:8080/c.png' => ['other.example.com:8080:93.184.216.35', 'other.example.com.:8080:93.184.216.35'],
        'http://93.184.216.36/d.png' => [],
    ]);
});

it('refuses a host without an address of the ip version the application asks for', function (string $version, ?string $code): void {
    Http::globalOptions(['force_ip_resolve' => $version]);
    Http::fake(['*' => Http::response('content')]);

    expect(refusalCode(fn (): Image => Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent()))->toBe($code);

    Http::assertSentCount($code === null ? 1 : 0);
})->with([
    'v4' => ['v4', null],
    'v6' => ['v6', 'host_did_not_resolve'],
]);

it('limits the time of all requests together', function (): void {
    config()->set('prism.request_timeout', 20);
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];
        usleep(50000);

        return str_ends_with($request->url(), 'a.png')
            ? Http::response('', 302, ['Location' => '/b.png'])
            : Http::response('content');
    });

    Image::fromUrl('https://example.com/a.png')->fetchPublicUrlContent();

    expect($timeouts)->toHaveCount(2)
        ->and($timeouts[0])->toBeLessThanOrEqual(20)
        ->and($timeouts[1])->toBeLessThan($timeouts[0] - 0.04);
});

it('makes no request when the time is up', function (): void {
    Http::fake();

    // cURL reads 0 as no limit.
    expect(fn (): Response => requestBounded('https://example.com/a.png', ['93.184.216.34'], seconds: 0.0))
        ->toThrow(PrismException::class, 'in time');

    Http::assertNothingSent();
});

it('throws when the server responds with an error or without content', function (int $status, string $body): void {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn (): Image => Image::fromUrl('https://example.com/a.png?key=secret')->fetchPublicUrlContent())
        ->toThrow(function (PrismException $e): void {
            expect($e)->not->toBeInstanceOf(PrismUrlRefused::class)
                ->and($e->getMessage())->not->toContain('secret');
        });
})->with([
    'not found' => [404, 'Not found'],
    'no content' => [200, ''],
]);
