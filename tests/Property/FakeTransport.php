<?php

declare(strict_types=1);

namespace Tests\Property;

use Closure;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * An `https` transport in this process, for the one stream that is read without
 * the HTTP client: the v1 address of Azure. It opens no connection.
 */
final class FakeTransport
{
    /** @var resource|null */
    public $context;

    /** @var (Closure(string, string): (string|StreamInterface))|null */
    private static ?Closure $server = null;

    private StreamInterface $body;

    /**
     * @template T
     *
     * @param  Closure(string, string): (string|StreamInterface)  $server  given the address and the body of a request
     * @param  Closure(): T  $run
     * @return T
     */
    public static function during(Closure $server, Closure $run): mixed
    {
        self::$server = $server;
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', self::class);

        try {
            return $run();
        } finally {
            stream_wrapper_restore('https');
            self::$server = null;
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->body = Utils::streamFor((self::$server)($path, (string) (stream_context_get_options($this->context)['http']['content'] ?? '')));

        return true;
    }

    public function stream_read(int $count): string|false
    {
        try {
            return $this->body->read($count);
        } catch (RuntimeException $failure) {
            if ($failure->getMessage() !== 'Unable to read from stream') {
                throw $failure;
            }

            // PHP tells of a read that fails with a warning.
            trigger_error('fgets(): '.$failure->getMessage(), E_USER_WARNING);

            return false;
        }
    }

    public function stream_eof(): bool
    {
        return $this->body->eof();
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}
