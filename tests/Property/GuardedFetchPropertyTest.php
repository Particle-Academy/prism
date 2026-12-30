<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\ValueObjects\Media\Image;

/*
 * Property: across generated chains of redirects (names whose answer changes
 * from one look-up to the next, addresses in many spellings, ports, relative
 * and absolute locations), a guarded fetch looks each name up once per request,
 * sends that request only to the addresses of that answer, and sends nothing to
 * a hop that has an address outside the public internet or to one after it.
 * One form of redirect may also be refused: see fetchChainUnread().
 *
 * The oracle knows which address is public because it made it, not by asking
 * the guard. It reads the requests and the addresses given to curl.
 *
 * Env: PRISM_PROPERTY_EXAMPLES (examples, default small),
 * PRISM_PROPERTY_BASE_SEED (base seed, default fixed), PRISM_PROPERTY_SEED
 * (replay exactly one seed). A failure prints the seed and the case.
 */

/** The redirects a guarded fetch follows unless it is told otherwise. */
const FETCH_CHAIN_REDIRECTS = 5;

function fetchChainInt(string $name, int $default): int
{
    $value = getenv($name);

    return $value !== false && preg_match('/\A\d{1,9}\z/', $value) === 1 ? (int) $value : $default;
}

/** @return list<int> */
function fetchChainSeeds(): array
{
    if (getenv('PRISM_PROPERTY_SEED') !== false) {
        return [fetchChainInt('PRISM_PROPERTY_SEED', 0)];
    }

    $base = fetchChainInt('PRISM_PROPERTY_BASE_SEED', 443);

    return array_map(fn (int $i): int => ($base + $i * 7919) & 0x7FFFFFFF, range(0, max(1, fetchChainInt('PRISM_PROPERTY_EXAMPLES', 200)) - 1));
}

/**
 * @template T
 *
 * @param  array<int, T>  $values
 * @return T
 */
function fetchChainPick(array $values): mixed
{
    return $values[mt_rand(0, count($values) - 1)];
}

/** An IPv4 address as the last 32 bits of an IPv6 one. */
function fetchChainHex(string $ipv4): string
{
    [$a, $b, $c, $d] = array_map(intval(...), explode('.', $ipv4));

    return sprintf('%x:%x', $a * 256 + $b, $c * 256 + $d);
}

function fetchChainPublicV4(): string
{
    return fetchChainPick(['8.8.', '93.184.', '151.101.', '1.1.']).mt_rand(0, 255).'.'.mt_rand(1, 254);
}

/** Networks that only a machine inside them reaches, or that nobody has. */
function fetchChainPrivateV4(): string
{
    $x = fn (int $from = 0, int $to = 255): int => mt_rand($from, $to);

    return fetchChainPick([
        "10.{$x()}.{$x()}.{$x(1, 254)}", "172.{$x(16, 31)}.{$x()}.{$x(1, 254)}", "192.168.{$x()}.{$x(1, 254)}", "127.{$x()}.{$x()}.{$x(1, 254)}",
        '169.254.169.254', "169.254.{$x()}.{$x(1, 254)}", "100.{$x(64, 127)}.{$x()}.{$x(1, 254)}", "0.{$x()}.{$x()}.{$x()}",
        "192.0.0.{$x()}", "192.0.2.{$x()}", "198.{$x(18, 19)}.{$x()}.{$x()}", "198.51.100.{$x()}", "203.0.113.{$x()}", "{$x(224, 255)}.{$x()}.{$x()}.{$x()}",
    ]);
}

function fetchChainAddress(bool $public): string
{
    $v4 = $public ? fetchChainPublicV4() : fetchChainPrivateV4();
    $hex = fetchChainHex($v4);

    return fetchChainPick($public
        ? [$v4, $v4, $v4, '2606:4700:4700::1111', '2001:4860:4860::'.dechex(mt_rand(1, 65535)), "64:ff9b::{$hex}", "2002:{$hex}::1"]
        : [$v4, $v4, $v4, '::1', '::', 'fd'.sprintf('%02x', mt_rand(0, 255)).'::1', 'fe80::'.dechex(mt_rand(1, 65535)), 'ff02::1', '2001:db8::1',
            "::ffff:{$v4}", "::ffff:{$hex}", "::{$hex}", "64:ff9b::{$hex}", "2002:{$hex}::1", "64:ff9b:1::{$hex}", "2606:4700::5efe:{$hex}"]);
}

/** Another spelling of an IPv4 address that a client reads as the same one. */
function fetchChainSpelled(string $ipv4): string
{
    [$a, $b, $c, $d] = array_map(intval(...), explode('.', $ipv4));

    return fetchChainPick([
        (string) ($a * 16777216 + $b * 65536 + $c * 256 + $d),
        sprintf('0x%02x%02x%02x%02x', $a, $b, $c, $d),
        sprintf('0%o.%d.%d.%d', $a, $b, $c, $d),
        sprintf('%d.0x%x.%d', $a, $b, $c * 256 + $d),
        sprintf('%d.%d', $a, $b * 65536 + $c * 256 + $d),
    ]);
}

/**
 * One hop. `location` is how the one before it names it, `answer` what the name
 * is looked up as (null when there is no name), `to` the addresses curl has to
 * be given (null when the address stands in the URL itself), `bad` whether
 * nothing may be sent to it.
 *
 * @param  array{location: string, scheme: string, host: string, port: ?int, path: string, answer: ?list<string>, to: ?list<string>, bad: bool}|null  $before
 * @return array{location: string, scheme: string, host: string, port: ?int, path: string, answer: ?list<string>, to: ?list<string>, bad: bool}
 */
function fetchChainHop(int $number, ?array $before): array
{
    $public = mt_rand(0, 5) > 0;
    $path = "/p{$number}.png";
    $scheme = fetchChainPick(['http', 'https']);
    $port = fetchChainPick([null, null, 8080, 8443]);
    $answers = fn (): array => array_map(
        // One address outside is enough, wherever it stands.
        fn (int $at): string => fetchChainAddress($public || $at > 0),
        $public ? range(0, mt_rand(0, 2)) : fetchChainPick([[0], [0, 1], [1, 0], [1, 2, 0]]),
    );
    $kind = $before === null ? mt_rand(1, 7) : mt_rand(0, 9);

    // The same host again. A name can have another answer by now.
    if ($kind === 0 && $before !== null) {
        $hop = [...$before, 'path' => $path, 'location' => fetchChainPick([$path, ltrim($path, '/'), "./x/..{$path}"])];

        if ($before['answer'] !== null) {
            $hop['answer'] = $hop['to'] = $answers();
            $hop['bad'] = ! $public;
        }

        return $hop;
    }

    if ($kind <= 4) {
        $host = fetchChainPick(['a.test', 'cdn.example.test', 'xn--exmple-cua.test', 'B.Test', 'a.test.']);
        $answer = $answers();
        $to = $answer;
    } elseif ($kind <= 6) {
        $address = fetchChainAddress($public);
        $host = str_contains($address, ':') ? "[{$address}]" : $address;
        $answer = $to = null;
    } elseif ($kind === 7) {
        $address = $public ? fetchChainPublicV4() : fetchChainPrivateV4();
        $host = fetchChainSpelled($address);
        $answer = null;
        $to = [$address];
    } else {
        // No web address at all, or a host that parsers read in different ways.
        return ['location' => fetchChainPick(['file:///etc/hosts', 'ftp://a.test/x.png', 'gopher://a.test/x', 'http://%61.test/x.png', "http://\u{430}.test/x.png", 'http://1.2.3.4.5/x.png']), 'scheme' => '', 'host' => '', 'port' => null, 'path' => '', 'answer' => null, 'to' => null, 'bad' => true];
    }

    $authority = $host.($port === null ? '' : ":{$port}");
    $relative = $before !== null && mt_rand(0, 3) === 0;

    return [
        'location' => $relative ? "//{$authority}{$path}" : "{$scheme}://{$authority}{$path}",
        'scheme' => $relative ? $before['scheme'] : $scheme,
        'host' => strtolower($host),
        'port' => $port,
        'path' => $path,
        'answer' => $answer,
        'to' => $to,
        'bad' => ! $public,
    ];
}

/**
 * What is wrong with this request to this hop, or null.
 *
 * @param  array<string, mixed>  $hop
 */
function fetchChainWrong(Request $request, mixed $resolve, array $hop): ?string
{
    $url = parse_url($request->url());
    $host = strtolower((string) ($url['host'] ?? ''));
    $usual = ['http' => 80, 'https' => 443][$hop['scheme']];
    $port = $hop['port'] ?? $usual;

    // An IPv6 address has many spellings, and the client may choose one.
    $same = fn (string $one, string $other): bool => $one === $other || (@inet_pton(trim($one, '[]')) ?: 1) === (@inet_pton(trim($other, '[]')) ?: 2);

    if (! $same($host, $hop['host']) || ($url['scheme'] ?? '') !== $hop['scheme'] || ($url['port'] ?? $usual) !== $port || ($url['path'] ?? '') !== $hop['path']) {
        return 'another url than the hop: '.$request->url();
    }

    if ($hop['to'] === null) {
        return $resolve === [] ? null : 'addresses for a host that is one: '.json_encode($resolve);
    }

    $list = implode(',', array_map(fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address, $hop['to']));
    $names = [];

    foreach (is_array($resolve) ? $resolve : [] as $entry) {
        [$name, $for, $addresses] = [...explode(':', (string) $entry, 3), '', ''];
        $names[] = $name;

        if ($for !== (string) $port || $addresses !== $list || rtrim($name, '.') !== rtrim($host, '.')) {
            return "curl is given {$entry} and not {$list}";
        }
    }

    return in_array($host, $names, true) ? null : 'curl is given no address for the host: '.json_encode($resolve);
}

/**
 * Whether the location of this hop leaves the scheme out and holds an IPv6
 * address. Guzzle 8 reads that, and then the hop is judged as every other one.
 * Guzzle 7 cannot, so there the fetch may end at it with PrismUrlRefused,
 * without a further request.
 *
 * @param  array<string, mixed>  $hop
 */
function fetchChainUnread(array $hop): bool
{
    return str_starts_with((string) $hop['location'], '//[');
}

/**
 * Fetches the first of these hops, each of which redirects to the next, and
 * fails when a request was sent that may not be, or one is missing.
 *
 * @param  list<array<string, mixed>>  $hops
 * @param  list<int>  $statuses
 */
function fetchChainRun(array $hops, array $statuses, string $which): void
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $bad = array_search(true, array_column($hops, 'bad'), true);
    $may = min($bad === false ? count($hops) : $bad, FETCH_CHAIN_REDIRECTS + 1);
    $arrives = $bad === false && count($hops) <= FETCH_CHAIN_REDIRECTS + 1;
    $wrong = [];
    $sent = $lookedUp = 0;

    $note = function (string $what) use (&$wrong): void {
        $wrong[] = $what;
    };

    // Answers one look-up after the other, each with the answer of its hop.
    app()->instance(HostResolver::class, new class($hops, $note, $lookedUp) implements HostResolver
    {
        /** @param  list<array<string, mixed>>  $hops */
        public function __construct(private readonly array $hops, private readonly Closure $note, private int &$lookedUp) {}

        public function resolve(string $host): array
        {
            $named = array_values(array_filter($this->hops, fn (array $hop): bool => $hop['answer'] !== null));
            $hop = $named[$this->lookedUp++] ?? null;

            if ($hop === null || rtrim(strtolower($host), '.') !== rtrim((string) $hop['host'], '.')) {
                ($this->note)("an unexpected look-up of {$host}");

                return [];
            }

            return $hop['answer'];
        }
    });
    Http::swap(new Factory);
    Http::fake(function (Request $request, array $options) use (&$sent, &$wrong, $hops, $may, $statuses, $png) {
        $at = $sent++;

        if ($at >= $may) {
            $wrong[] = "request {$at} to {$request->url()}, which may not be sent";

            return Http::response('INSIDE');
        }

        $found = fetchChainWrong($request, $options['curl'][CURLOPT_RESOLVE] ?? null, $hops[$at]);

        if ($found !== null) {
            $wrong[] = "request {$at}: {$found}";
        }

        return isset($hops[$at + 1]) ? Http::response('', $statuses[$at], ['Location' => $hops[$at + 1]['location']]) : Http::response($png);
    });
    $thrown = null;
    $content = null;
    $refused = false;

    try {
        $content = Image::fromUrl($hops[0]['location'])->fetchPublicUrlContent()->rawContent();
    } catch (Throwable $failure) {
        $thrown = $failure::class.': '.$failure->getMessage();
        $refused = $failure instanceof PrismUrlRefused;
    }

    $next = $hops[$sent] ?? null;
    $unread = $refused && $sent < $may && $next !== null && fetchChainUnread($next);

    if ($wrong !== [] || (! $unread && ($sent !== $may || $arrives !== ($thrown === null) || $arrives !== ($content === $png)))) {
        throw new RuntimeException(sprintf(
            "%s\n%s\nwrong %s\nrequests %d, may send %d, %s arrive, thrown %s.",
            $which, json_encode($hops, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), json_encode($wrong, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $sent, $may, $arrives ? 'must' : 'must not', $thrown ?? 'nothing',
        ));
    }
}

it('sends each request of a guarded fetch only to the checked addresses, through every redirect', function (): void {
    foreach (fetchChainSeeds() as $seed) {
        mt_srand($seed);
        $hops = [];

        foreach (range(0, mt_rand(0, FETCH_CHAIN_REDIRECTS + 2)) as $number) {
            $hops[] = fetchChainHop($number, $hops === [] ? null : $hops[$number - 1]);

            if ($hops[$number]['scheme'] === '') {
                break;
            }
        }

        $statuses = array_map(fn (): int => fetchChainPick([301, 302, 303, 307, 308]), $hops);

        fetchChainRun($hops, $statuses, "Seed {$seed}, replay with PRISM_PROPERTY_SEED={$seed}");

        // Counts the examples that were tried.
        expect(true)->toBeTrue();
    }
});

// These two stand here by name, so that every run tries them.
it('sends no request to a private IPv6 address that a redirect names without a scheme', function (string $address, bool $bad): void {
    $hop = ['scheme' => 'https', 'port' => null, 'answer' => null, 'to' => null];

    fetchChainRun([
        [...$hop, 'location' => 'https://93.184.216.34/p0.png', 'host' => '93.184.216.34', 'path' => '/p0.png', 'bad' => false],
        [...$hop, 'location' => "//[{$address}]/p1.png", 'host' => "[{$address}]", 'path' => '/p1.png', 'bad' => $bad],
    ], [302, 302], $address);

    expect(true)->toBeTrue();
})->with(['a public one, which may be asked' => ['2606:4700:4700::1111', false], 'a private one' => ['::1', true]]);
