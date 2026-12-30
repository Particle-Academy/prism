<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\ElevenLabs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Audio\AudioResponse as TextToSpeechResponse;
use Prism\Prism\Audio\SpeechToTextRequest;
use Prism\Prism\Audio\TextResponse as SpeechToTextResponse;
use Prism\Prism\Audio\TextToSpeechRequest;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Models\Listing;
use Prism\Prism\Models\ListModelsRequest;
use Prism\Prism\Models\Model;
use Prism\Prism\Providers\ElevenLabs\Handlers\Audio;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\ProviderKey;
use Prism\Prism\Support\TraceArguments;
use Throwable;

class ElevenLabs extends Provider
{
    use InitializesClient;

    public function __construct(
        #[\SensitiveParameter] public readonly string $apiKey,
        #[\SensitiveParameter] public readonly string $url = 'https://api.elevenlabs.io/v1/',
    ) {}

    /** @return list<Model> */
    #[\Override]
    public function listModels(?ListModelsRequest $request = null): array
    {
        try {
            $request ??= new ListModelsRequest;

            return (new Listing($this->client($request->clientOptions(), $request->clientRetry())))->all('elevenlabs');
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    #[\Override]
    public function textToSpeech(TextToSpeechRequest $request): TextToSpeechResponse
    {
        $handler = new Audio(
            $this->client(
                $request->clientOptions(),
                $request->clientRetry()
            )
        );

        try {
            return $handler->handleTextToSpeech($request);
        } catch (RequestException $e) {
            $this->handleRequestException($request->model(), $e);
        }
    }

    #[\Override]
    public function speechToText(SpeechToTextRequest $request): SpeechToTextResponse
    {
        $handler = new Audio(
            $this->client(
                $request->clientOptions(),
                $request->clientRetry()
            )
        );

        try {
            return $handler->handleSpeechToText($request);
        } catch (RequestException $e) {
            $this->handleRequestException($request->model(), $e);
        }
    }

    public function handleRequestException(string $model, RequestException $e): never
    {
        $response = $e->response;
        $body = $response->json() ?? [];
        $status = $response->status();

        $message = $body['detail']['message']
            ?? $body['detail']
            ?? $body['message']
            ?? 'Unknown error from ElevenLabs API';

        if ($status === 429) {
            $retryAfter = $response->header('Retry-After') ? (int) $response->header('Retry-After') : null;
            throw PrismRateLimitedException::make([], $retryAfter, $e);
        }

        throw PrismException::providerResponseError(
            vsprintf('ElevenLabs Error [%s]: %s', [$status, $message])
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(#[\SensitiveParameter] array $options = [], array $retry = [], #[\SensitiveParameter] ?string $baseUrl = null): PendingRequest
    {
        return $this->baseClient()
            ->withHeaders([
                'xi-api-key' => ProviderKey::clean($this->apiKey),
            ])
            ->withOptions($options)
            ->when($retry !== [], fn ($client) => $client->retry(...StreamDeadline::retryArguments($retry)))
            ->baseUrl($baseUrl ?? $this->url);
    }
}
