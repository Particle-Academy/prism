<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\Json;

trait HandlesHttpRequests
{
    protected Response $httpResponse;

    /**
     * @return array<string, mixed>
     */
    abstract public static function buildHttpRequestPayload(PrismRequest $request): array;

    protected function sendRequest(): void
    {
        /** @var Response $response */
        $response = $this->client->post(
            'messages',
            static::buildHttpRequestPayload($this->request)
        );

        $this->httpResponse = $response;

        $this->handleResponseErrors();
    }

    /**
     * The reply's `content` with its empty objects kept, for what is stored
     * to be replayed.
     */
    protected function replayContent(): mixed
    {
        return data_get(Json::replyBody($this->httpResponse->body()), 'content');
    }

    protected function handleResponseErrors(): void
    {
        $data = $this->httpResponse->json();

        if (data_get($data, 'type') === 'error') {
            throw PrismException::providerResponseError(vsprintf(
                'Anthropic Error: [%s] %s',
                [
                    data_get($data, 'error.type', 'unknown'),
                    data_get($data, 'error.message'),
                ]
            ));
        }
    }
}
