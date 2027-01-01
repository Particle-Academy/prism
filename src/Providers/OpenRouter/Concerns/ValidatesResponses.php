<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Concerns;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponses
{
    use ExtractsErrorDetails;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('OpenRouter Error: Empty response');
        }

        if (BodyError::endsReply($data)) {
            $this->handleOpenRouterError($data);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleOpenRouterError(array $data): void
    {
        $errorData = data_get($data, 'error', []);
        $errorData = is_array($errorData) ? $errorData : ['message' => $errorData];

        $code = data_get($errorData, 'code');
        $metadata = data_get($errorData, 'metadata', []);
        $details = $this->extractErrorDetails($errorData);
        $message = $details['message'];
        $providerLabel = $this->formatProviderLabel($details['providerName']);

        if ($code === 403 && isset($metadata['reasons'])) {
            throw PrismException::providerResponseError(sprintf(
                'OpenRouter Moderation Error%s: %s. Reasons: %s',
                $providerLabel,
                $message,
                BodyError::text($metadata['reasons']) ?? 'not given'
            ));
        }

        if ($details['providerName'] !== null) {
            throw PrismException::providerResponseError(sprintf(
                'OpenRouter Provider Error%s: %s',
                $providerLabel,
                $message
            ));
        }

        throw PrismException::providerResponseError(sprintf(
            'OpenRouter Error [%s]: %s',
            BodyError::label($code),
            $message
        ));
    }
}
