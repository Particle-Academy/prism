<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Groq\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;
use Prism\Prism\ValueObjects\ProviderRateLimit;

trait ValidateResponse
{
    protected function validateResponse(Response $response): void
    {
        $data = $response->json();

        if (! $data || BodyError::endsReply($data)) {
            throw PrismException::providerResponseError('Groq Error:  '.BodyError::line($data));
        }
    }

    /**
     * @return ProviderRateLimit[]
     */
    abstract protected function processRateLimits(Response $response): array;
}
