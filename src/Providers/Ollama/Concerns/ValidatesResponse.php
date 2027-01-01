<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama\Concerns;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponse
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if (! $data || BodyError::endsReply($data)) {
            throw PrismException::providerResponseError('Ollama Error: '.(BodyError::message($data, 'unknown') ?? 'unknown'));
        }
    }
}
