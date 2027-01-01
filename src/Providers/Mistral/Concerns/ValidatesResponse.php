<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Mistral\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Mistral\Support\ErrorText;
use Prism\Prism\Support\BodyError;
use Prism\Prism\ValueObjects\ProviderRateLimit;

trait ValidatesResponse
{
    protected function validateResponse(Response $response): void
    {
        $data = $response->json();

        if (! $data || data_get($data, 'object') === 'error') {
            throw PrismException::providerResponseError(vsprintf(
                'Mistral Error: [%s] %s',
                [
                    BodyError::label(data_get($data, 'type')),
                    BodyError::text(ErrorText::of(data_get($data, 'message')) ?? data_get($data, 'message')) ?? 'unknown',
                ]
            ));
        }

        if (BodyError::endsReply($data)) {
            throw PrismException::providerResponseError(vsprintf(
                'Mistral Error: [%s] %s',
                [
                    BodyError::label(data_get($data, 'error.type')),
                    BodyError::text(ErrorText::of(data_get($data, 'error.message'))) ?? BodyError::message($data, 'unknown') ?? 'unknown',
                ]
            ));
        }
    }

    /**
     * @return ProviderRateLimit[]
     */
    abstract protected function processRateLimits(Response $response): array;
}
