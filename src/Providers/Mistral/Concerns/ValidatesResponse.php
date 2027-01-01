<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Mistral\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Mistral\Support\ErrorText;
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
                    data_get($data, 'type', 'unknown'),
                    ErrorText::of(data_get($data, 'message')) ?? 'unknown',
                ]
            ));
        }

        $error = data_get($data, 'error');

        if ($error) {
            $type = data_get($error, 'type');

            throw PrismException::providerResponseError(vsprintf(
                'Mistral Error: [%s] %s',
                [
                    is_string($type) ? $type : 'unknown',
                    ErrorText::of(is_array($error) ? ($error['message'] ?? null) : $error) ?? 'unknown',
                ]
            ));
        }
    }

    /**
     * @return ProviderRateLimit[]
     */
    abstract protected function processRateLimits(Response $response): array;
}
