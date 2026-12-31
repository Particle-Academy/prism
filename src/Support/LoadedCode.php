<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

/**
 * Whether a source file still holds the code this process runs.
 *
 * It does when the file last changed before its code can have been loaded: in this process, or in
 * the opcode cache this process reads. When that cannot be known, the answer is no.
 *
 * @internal
 */
class LoadedCode
{
    /** Every request loads its files again. With any other server interface the process may live on. */
    private const LOADS_PER_REQUEST = ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed', 'cli-server'];

    /** @var array<string, bool> */
    private array $unchanged = [];

    /**
     * @param  int|null  $began  when this process or request began, null when that cannot be known
     * @param  array{since: int, restarted: int, revalidates: ?int}|false|null  $cache  the opcode cache: when it began and was last emptied, and after how many seconds it looks for a newer file (null: never). False without a cache, null when that cannot be known.
     */
    public function __construct(private readonly ?int $began, private readonly array|false|null $cache) {}

    public static function ofThisProcess(): self
    {
        $began = $_SERVER['REQUEST_TIME'] ?? null;
        $began = is_int($began) && in_array(PHP_SAPI, ['cli', ...self::LOADS_PER_REQUEST], true) ? $began : null;

        return new self($began, self::cache());
    }

    public function isUnchanged(string $file): bool
    {
        return $this->unchanged[$file] ??= $this->changedBeforeLoading($file);
    }

    protected function changedBeforeLoading(string $file): bool
    {
        if ($this->cache === null || str_contains($file, '://')) {
            return false;
        }

        clearstatcache(true, $file);
        $written = is_file($file) ? (int) filemtime($file) : 0;
        $changed = $written === 0 ? 0 : max($written, (int) filectime($file));

        if ($changed === 0) {
            return false;
        }

        if ($this->cache === false) {
            return $this->began !== null && $changed < $this->began;
        }

        if ($this->began === null) {
            return $changed < $this->cache['since'];
        }

        $emptied = max($this->cache['since'], $this->cache['restarted']);

        if ($changed < min($emptied, $this->began)) {
            return true;
        }

        // The cache compares the time a file was written, so it notices a file written after it began.
        return $this->cache['revalidates'] !== null
            && $written >= $emptied
            && $changed < $this->began - $this->cache['revalidates'];
    }

    /** @return array{since: int, restarted: int, revalidates: ?int}|false|null */
    protected static function cache(): array|false|null
    {
        if (! extension_loaded('Zend OPcache')) {
            return false;
        }

        if (PHP_SAPI === 'cli' && ! filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $settings = ini_get_all('zend opcache');

        if (is_array($settings) && ! filter_var($settings['opcache.enable']['global_value'] ?? true, FILTER_VALIDATE_BOOL)) {
            return false;
        }

        // Code in a file cache may be older than the cache in memory.
        if (! function_exists('opcache_get_status') || (string) ini_get('opcache.file_cache') !== '') {
            return null;
        }

        $times = (@opcache_get_status(false) ?: [])['opcache_statistics'] ?? null;

        if (! is_array($times) || ! is_int($times['start_time'] ?? null) || ! is_int($times['last_restart_time'] ?? null)) {
            return null;
        }

        // Preloaded code stays as it was when the server began.
        $preloads = (string) ini_get('opcache.preload') !== '';

        return [
            'since' => $times['start_time'],
            'restarted' => $preloads ? 0 : $times['last_restart_time'],
            'revalidates' => ! $preloads && filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOL)
                ? (int) ini_get('opcache.revalidate_freq')
                : null,
        ];
    }
}
