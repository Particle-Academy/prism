<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Azure\Concerns;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRefusalException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponses
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('Azure Error: Empty response');
        }

        $error = BodyError::messageOfReply($data);

        if ($error !== null) {
            throw PrismException::providerResponseError("Azure Error: {$error}");
        }
    }

    /**
     * A refusal counts before the text, the calls and the finish reason beside it.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PrismRefusalException
     */
    protected function throwOnRefusal(array $data): void
    {
        $refusal = data_get($data, 'choices.0.message.refusal');

        if (is_string($refusal) && $refusal !== '') {
            throw new PrismRefusalException($refusal, 'Azure');
        }
    }
}
