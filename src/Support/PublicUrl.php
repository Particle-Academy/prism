<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismUrlRefused;

/**
 * Checks that a URL is http or https and that its host is a public address,
 * or a name for which every address is public.
 *
 * The name is resolved again when the request is made, so this does not
 * replace network rules on a server that must not reach internal hosts.
 */
class PublicUrl
{
    /** Private, local and reserved ranges. IPv6 outside 2000::/3 is never public. */
    protected const NOT_PUBLIC = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
        '2001::/23', '2001:db8::/32', '3fff::/20',
    ];

    /** IPv6 ranges that carry the real IPv4 address (NAT64, 6to4), with its position in bytes. */
    protected const CARRIES_IPV4 = ['64:ff9b::/96' => 12, '2002::/16' => 2];

    /**
     * @throws PrismUrlRefused
     */
    public static function assert(string $url, HostResolver $resolver): void
    {
        $parts = parse_url($url) ?: [];

        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            throw new PrismUrlRefused('scheme_not_allowed', 'Only http and https URLs can be fetched.');
        }

        $host = trim($parts['host'] ?? '', '[]');

        // Only characters that every client reads the same way.
        if (preg_match('/\A[a-z0-9._:-]+\z/i', $host) !== 1 || str_contains(static::authority($url), chr(92))) {
            throw new PrismUrlRefused('private_address_refused', 'The host of the URL is not a plain host name or address. Write an international name in its punycode (xn--) form.');
        }

        $literal = static::literalAddress($host);
        $addresses = $literal === null ? $resolver->resolve($host) : [$literal];

        if ($addresses === []) {
            throw new PrismUrlRefused('host_did_not_resolve', 'The host of the URL could not be resolved.');
        }

        foreach ($addresses as $address) {
            if (! static::isPublicAddress($address)) {
                throw new PrismUrlRefused('private_address_refused', 'The host of the URL is not a public address.');
            }
        }
    }

    public static function isPublicAddress(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        // ISATAP carries an IPv4 address in the last four bytes, under any prefix.
        if (strlen($packed) === 16 && (ord($packed[8]) & 0xFC) === 0 && substr($packed, 9, 3) === "\x00\x5E\xFE"
            && ! static::isPublicAddress((string) inet_ntop(substr($packed, 12)))) {
            return false;
        }

        foreach (static::CARRIES_IPV4 as $range => $position) {
            if (static::inRange($packed, $range)) {
                return static::isPublicAddress((string) inet_ntop(substr($packed, $position, 4)));
            }
        }

        if (strlen($packed) === 16 && ! static::inRange($packed, '2000::/3')) {
            return false;
        }

        foreach (static::NOT_PUBLIC as $range) {
            if (static::inRange($packed, $range)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The address a host spells, or null when it is a name. HTTP clients also
     * accept IPv4 addresses with fewer than four parts, and hexadecimal and
     * octal parts, so those are read here as well. A host that looks like an
     * address but is not a valid one is returned as it is.
     */
    protected static function literalAddress(string $host): ?string
    {
        if (str_contains($host, ':')) {
            return $host;
        }

        $parts = explode('.', rtrim(strtolower($host), '.'));

        if (preg_match('/\A(0x[0-9a-f]*|\d+)\z/', (string) end($parts)) !== 1) {
            return null;
        }

        $value = 0;

        foreach ($parts as $index => $part) {
            // The last part fills all the bytes that are left.
            $bytes = $index === count($parts) - 1 ? 4 - $index : 1;
            $number = match (1) {
                preg_match('/\A0x[0-9a-f]{0,8}\z/', $part) => (int) hexdec(substr($part, 2)),
                preg_match('/\A0[0-7]{1,11}\z/', $part) => (int) octdec($part),
                preg_match('/\A(0|[1-9]\d{0,9})\z/', $part) => (int) $part,
                default => null,
            };

            if ($number === null || $bytes < 1 || $number >= 256 ** $bytes) {
                return $host;
            }

            $value += $number * 256 ** (4 - $index - $bytes);
        }

        return implode('.', [$value >> 24, ($value >> 16) & 255, ($value >> 8) & 255, $value & 255]);
    }

    protected static function authority(string $url): string
    {
        $rest = substr($url, (int) strpos($url, '//') + 2);

        return substr($rest, 0, strcspn($rest, '/?#'));
    }

    protected static function inRange(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = (string) inet_pton($network);

        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $mask = str_pad(str_repeat("\xFF", intdiv((int) $bits, 8)).chr((0xFF00 >> ((int) $bits % 8)) & 0xFF), strlen($packed), "\x00");

        return ($packed & $mask) === $network;
    }
}
