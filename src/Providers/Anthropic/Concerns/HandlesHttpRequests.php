<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\Json;
use Prism\Prism\Support\ReceivedToolCallIds;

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
        return data_get($this->withReceivedIds(Json::replyBody($this->httpResponse->body())), 'content');
    }

    /**
     * The reply, every `tool_use` block received without an id given one,
     * the same one on every read of the reply.
     *
     * @return array<string, mixed>
     */
    protected function reply(): array
    {
        $data = $this->withReceivedIds($this->httpResponse->json());

        return is_array($data) ? $data : [];
    }

    protected function withReceivedIds(mixed $data): mixed
    {
        return ReceivedToolCallIds::fill($this->httpResponse, $data, 'content', 'anthropic', type: 'tool_use', format: '/\A[a-zA-Z0-9_-]+\z/D');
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
