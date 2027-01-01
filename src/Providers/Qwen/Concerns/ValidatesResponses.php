<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Qwen\Concerns;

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
            throw PrismException::providerResponseError('Qwen Error: Empty response');
        }

        $code = data_get($data, 'code');
        if (! in_array($code, [null, '', []], true)) {
            throw PrismException::providerResponseError(
                sprintf('Qwen Error [%s]: %s', BodyError::label($code), BodyError::text(data_get($data, 'message')) ?? 'Unknown error')
            );
        }

        $error = BodyError::messageOfReply($data);

        if ($error !== null) {
            throw PrismException::providerResponseError(
                sprintf('Qwen Error [%s]: %s', BodyError::label(data_get($data, 'error.code') ?? data_get($data, 'error.type')), $error)
            );
        }
    }
}
