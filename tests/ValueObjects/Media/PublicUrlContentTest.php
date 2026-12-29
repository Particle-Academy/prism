<?php

declare(strict_types=1);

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
    ['100.64.0.1', false],
    ['127.0.0.1', false],
    ['169.254.1.1', false],
    ['192.168.1.1', false],
    ['198.19.0.1', false],
    ['224.0.0.1', false],
    ['255.255.255.255', false],
    ['2606:4700:4700::1111', true],
    ['::1', false],
    ['fe80::1', false],
    ['fc00::1', false],
    ['ff02::1', false],
    ['2001:db8::1', false],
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
    $server = proc_open([PHP_BINARY, '-r', $script, '--', $body], [1 => ['pipe', 'w']], $pipes);
    $address = trim((string) fgets($pipes[1]));

    $media = new class extends Image
    {
        public function request(string $url, int $maxBytes, float $seconds): void
        {
            $this->requestBounded($url, $maxBytes, $seconds);
        }
    };

    $started = microtime(true);

    try {
        expect(fn () => $media->request("http://{$address}/a.png?key=secret", $maxBytes, $seconds))
            ->toThrow(function (PrismException $e) use ($message): void {
                expect($e->getMessage())->toBe($message)->and($e->getPrevious())->toBeNull();
            });
        expect(microtime(true) - $started)->toBeLessThan(5);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
})->with([
    'size' => [str_repeat('x', 1000), 100000, 8.0, 'The media is larger than 100000 bytes.'],
    'time' => ['x', 100000, 1.0, 'The media URL could not be fetched.'],
]);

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
