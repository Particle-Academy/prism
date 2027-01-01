<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Requesty\Concerns;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponses
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('Requesty Error: Empty response');
        }

        if (BodyError::endsReply($data)) {
            $this->handleRequestyError($data);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRequestyError(array $data): void
    {
        $error = data_get($data, 'error', []);
        $code = data_get($error, 'code');
        $message = BodyError::message($data) ?? 'Unknown error';
        $metadata = data_get($error, 'metadata', []);

        $provider = BodyError::text(data_get($metadata, 'provider_name'));

        if ($code === 403 && isset($metadata['reasons'])) {
            throw PrismException::providerResponseError(sprintf(
                'Requesty Moderation Error%s: %s. Reasons: %s',
                $provider === null ? '' : " ({$provider})",
                $message,
                BodyError::text($metadata['reasons']) ?? 'not given'
            ));
        }

        if ($provider !== null) {
            throw PrismException::providerResponseError(sprintf(
                'Requesty Provider Error (%s): %s',
                $provider,
                $message
            ));
        }

        throw PrismException::providerResponseError(sprintf(
            'Requesty Error [%s]: %s',
            BodyError::label($code),
            $message
        ));
    }
}
