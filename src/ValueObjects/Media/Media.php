<?php

namespace Prism\Prism\ValueObjects\Media;

use finfo;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\Support\PublicUrl;

/**
 * @implements Arrayable<string, mixed>
 */
class Media implements Arrayable
{
    use HasProviderOptions;

    protected ?string $fileId = null;

    protected ?string $localPath = null;

    protected ?string $storagePath = null;

    protected ?string $rawContent = null;

    protected ?string $filename = null;

    public function __construct(
        public ?string $url = null,
        public ?string $base64 = null,
        public ?string $mimeType = null) {}

    public static function fromFileId(string $fileId): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;
        $instance->fileId = $fileId;

        return $instance;
    }

    /**
     * @deprecated Use `fromLocalPath()` instead.
     */
    public static function fromPath(string $path): static
    {
        return self::fromLocalPath($path);
    }

    public static function fromLocalPath(string $path, ?string $mimeType = null): static
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("$path is not a file");
        }

        $content = file_get_contents($path) ?: '';

        if ($content === '' || $content === '0') {
            throw new InvalidArgumentException("$path is empty");
        }

        if (! $mimeType && ! ($mimeType = File::mimeType($path))) {
            throw new InvalidArgumentException("Could not determine mime type for {$path}");
        }

        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->localPath = $path;
        $instance->rawContent = $content;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromStoragePath(string $path, ?string $diskName = null): static
    {
        /** @var FilesystemAdapter */
        $disk = Storage::disk($diskName);

        $diskName ??= 'default';

        if (! $disk->exists($path)) {
            throw new InvalidArgumentException("$path does not exist on the '$diskName' disk");
        }

        $content = $disk->get($path);

        if (! $content) {
            throw new InvalidArgumentException("$path on the '$diskName' disk is empty.");
        }

        $mimeType = $disk->mimeType($path);

        if (! $mimeType) {
            throw new InvalidArgumentException("Could not determine mime type for {$path} on the '$diskName' disk");
        }

        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->storagePath = $path;
        $instance->rawContent = $content;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromUrl(string $url, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->url = $url;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromRawContent(string $rawContent, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->rawContent = $rawContent;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public static function fromBase64(string $base64, ?string $mimeType = null): static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static;

        $instance->base64 = $base64;
        $instance->mimeType = $mimeType;

        return $instance;
    }

    public function as(string $name): self
    {
        $this->filename = $name;

        return $this;
    }

    public function filename(): ?string
    {
        return $this->filename;
    }

    public function isFileId(): bool
    {
        return $this->fileId !== null;
    }

    public function isFile(): bool
    {
        return $this->localPath !== null || $this->storagePath !== null;
    }

    public function isUrl(): bool
    {
        return $this->url !== null;
    }

    public function hasBase64(): bool
    {
        return $this->hasRawContent();
    }

    public function hasMimeType(): bool
    {
        return $this->mimeType !== null;
    }

    /**
     * Whether the bytes can be read without a network request. A URL alone does
     * not count: call fetchUrlContent() first to download it.
     */
    public function hasRawContent(): bool
    {
        if ($this->base64 !== null) {
            return true;
        }
        if ($this->rawContent !== null) {
            return true;
        }

        return $this->isFile();
    }

    public function hasUrl(): bool
    {
        return $this->url !== null;
    }

    public function fileId(): ?string
    {
        return $this->fileId;
    }

    public function localPath(): ?string
    {
        return $this->localPath;
    }

    public function storagePath(): ?string
    {
        return $this->storagePath;
    }

    public function url(): ?string
    {
        return $this->url;
    }

    /**
     * The bytes, or null when there are none to read. Never makes a network
     * request: call fetchUrlContent() first for media built from a URL.
     */
    public function rawContent(): ?string
    {
        if ($this->rawContent) {
            return $this->rawContent;
        }
        if ($this->localPath) {
            $this->rawContent = file_get_contents($this->localPath) ?: null;
        } elseif ($this->storagePath) {
            $this->rawContent = Storage::get($this->storagePath);
        } elseif ($this->hasBase64()) {
            $this->rawContent = base64_decode((string) $this->base64);
        }

        return $this->rawContent;
    }

    public function base64(): ?string
    {
        if ($this->base64) {
            return $this->base64;
        }

        $content = $this->rawContent();

        if ($content === null) {
            return null;
        }

        return $this->base64 = base64_encode($content);
    }

    public function mimeType(): ?string
    {
        if ($this->mimeType === null && $content = $this->rawContent()) {
            $this->mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: null;
        }

        $this->mimeType = match ($this->mimeType) {
            'audio/x-wav', 'audio/wave', 'audio/x-pn-wav', 'audio/vnd.wave' => 'audio/wav',
            default => $this->mimeType,
        };

        return $this->mimeType;
    }

    /**
     * @return resource
     */
    public function resource()
    {
        if ($this->localPath) {
            $resource = fopen($this->localPath, 'r');
            if ($resource === false) {
                throw new InvalidArgumentException("Cannot open file: {$this->localPath}");
            }

            return $resource;
        }

        if ($this->rawContent || $this->base64) {
            return $this->createStreamFromContent($this->rawContent());
        }

        if ($this->isUrl()) {
            throw new InvalidArgumentException('This media was built from a URL and has not been downloaded. Call fetchUrlContent() on it first.');
        }

        throw new InvalidArgumentException('Cannot create resource from media');
    }

    /**
     * Download the URL, so the bytes can be read. The URL is requested as it
     * is, without any checks: only call this for a URL you trust, and
     * fetchPublicUrlContent() for any other.
     */
    public function fetchUrlContent(): static
    {
        if (! $this->url) {
            return $this;
        }

        /** @var Response */
        $response = Http::get($this->url);
        $content = $response->body();

        if (! $content) {
            throw new InvalidArgumentException("{$this->url} returns no content.");
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);

        if (! $mimeType) {
            throw new InvalidArgumentException("Could not determine mime type for {$this->url}.");
        }

        $this->rawContent = $content;

        return $this;
    }

    /**
     * Download a URL you did not choose yourself, such as one from user input
     * or from a model. The URL, and every redirect, must be http or https and
     * must point to a public address. The download is limited in size, and
     * `prism.request_timeout` limits the time of the whole call.
     *
     * @throws PrismUrlRefused
     */
    public function fetchPublicUrlContent(int $maxRedirects = 5, int $maxBytes = 32 * 1024 * 1024): static
    {
        if (! $this->url) {
            return $this;
        }

        $url = $this->url;
        $deadline = microtime(true) + max(1, (int) config('prism.request_timeout', 30));

        for ($redirects = 0; ; $redirects++) {
            try {
                $addresses = PublicUrl::assert($url, resolve(HostResolver::class));
            } catch (PrismUrlRefused $refused) {
                throw $redirects === 0
                    ? $refused
                    : new PrismUrlRefused('redirect_refused', 'The media URL redirected to a URL that cannot be fetched.');
            }

            $response = $this->requestBounded($url, $addresses, $maxBytes, $deadline - microtime(true));

            if (! $response->redirect() || $response->header('Location') === '') {
                break;
            }

            if ($redirects >= $maxRedirects) {
                throw new PrismUrlRefused('too_many_redirects', "The media URL redirected more than {$maxRedirects} times.");
            }

            try {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));
            } catch (InvalidArgumentException) {
                throw new PrismUrlRefused('redirect_refused', 'The media URL redirected to a URL that cannot be fetched.');
            }
        }

        if (! $response->successful()) {
            throw new PrismException("The media URL could not be fetched: the server responded with status {$response->status()}.");
        }

        if ($response->body() === '') {
            throw new PrismException('The media URL returned no content.');
        }

        $this->rawContent = $response->body();

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'base64' => $this->base64,
            'mime_type' => $this->mimeType,
            'file_id' => $this->fileId,
            'local_path' => $this->localPath,
            'storage_path' => $this->storagePath,
            'filename' => $this->filename,
        ];
    }

    /**
     * One GET request to one of the given addresses, that is stopped once the
     * response is over the limit, or when the time is up.
     *
     * @param  array<int, string>  $addresses
     */
    protected function requestBounded(string $url, array $addresses, int $maxBytes, float $seconds): Response
    {
        // Only cURL limits the time of a whole request, and can be told which
        // addresses to use: more than one since 7.59.0.
        if (! function_exists('curl_exec') || (curl_version()['version_number'] ?? 0) < 0x073B00) {
            throw new PrismException('fetchPublicUrlContent() needs the curl PHP extension with libcurl 7.59.0 or later.');
        }

        if ($seconds <= 0) {
            throw new PrismException('The media URL could not be fetched in time.');
        }

        $client = Http::withoutRedirecting();
        $version = $client->getOptions()['force_ip_resolve'] ?? null;

        // cURL looks the name up again when no given address has the IP version
        // that the application asks for.
        if ($version !== null && array_filter($addresses, fn (string $address): bool => str_contains($address, ':') === ($version === 'v6')) === []) {
            throw new PrismUrlRefused('host_did_not_resolve', "The host of the URL has no IP{$version} address.");
        }

        $body = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));

        try {
            /** @var Response $response */
            $response = $client
                ->withOptions([
                    'curl' => [CURLOPT_RESOLVE => PublicUrl::curlResolve($url, $addresses)],
                    'sink' => StreamWrapper::getResource(new DroppingStream($body, $maxBytes + 1)),
                    'timeout' => $seconds,
                ])
                ->get($url);
        } catch (HttpClientException|GuzzleException) {
            // No previous exception: its message can contain the full URL.
            $response = null;
        }

        if ($body->getSize() > $maxBytes) {
            throw new PrismUrlRefused('media_too_large', "The media is larger than {$maxBytes} bytes.");
        }

        return $response ?? throw new PrismException('The media URL could not be fetched.');
    }

    /**
     * @return resource
     */
    protected function createStreamFromContent(?string $content)
    {
        if ($content === null) {
            throw new InvalidArgumentException('Cannot create stream from null content');
        }

        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new InvalidArgumentException('Cannot create memory stream');
        }

        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
