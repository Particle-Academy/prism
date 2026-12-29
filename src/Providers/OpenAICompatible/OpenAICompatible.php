<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAICompatible\Handlers\Text;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class OpenAICompatible extends Provider
{
    use InitializesClient;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        #[\SensitiveParameter] public readonly string $apiKey = '',
        #[\SensitiveParameter] public readonly array $headers = [],
    ) {}

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $handler = new Text(
            $this->client($request->clientOptions(), $request->clientRetry()),
            $this->name
        );

        return $handler->handle($request);
    }

    #[\Override]
    public function handleRequestException(string $model, RequestException $e): never
    {
        $statusCode = $e->response->getStatusCode();

        if (in_array($statusCode, [413, 429, 529], true)) {
            parent::handleRequestException($model, $e);
        }

        $data = $e->response->json();

        throw PrismException::providerRequestErrorWithDetails(
            provider: $this->name,
            statusCode: $statusCode,
            errorType: self::firstString($data, ['error.type']),
            errorMessage: self::firstString($data, ['error.message', 'error', 'message', 'detail']),
            previous: $e
        );
    }

    /**
     * Services put their error message in different places.
     *
     * @param  array<int, string>  $keys
     */
    protected static function firstString(mixed $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_string($value = data_get($data, $key))) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(array $options = [], array $retry = []): PendingRequest
    {
        return $this->baseClient()
            ->when($this->apiKey, fn ($client) => $client->withToken($this->apiKey))
            ->withHeaders($this->headers)
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...$retry))
            ->baseUrl($this->url);
    }
}
