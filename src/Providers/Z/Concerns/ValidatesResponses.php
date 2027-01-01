<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Z\Concerns;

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
            throw PrismException::providerResponseError('Z Error: Empty response');
        }

        $error = BodyError::messageOfReply($data);

        if ($error !== null) {
            throw PrismException::providerResponseError("Z Error: {$error}");
        }
    }
}
