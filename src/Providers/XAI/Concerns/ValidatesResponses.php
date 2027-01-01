<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\XAI\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponses
{
    protected function validateResponse(Response $response): void
    {
        $data = $response->json();

        if (! $data || BodyError::endsReply($data)) {
            throw PrismException::providerResponseError('XAI Error:  '.BodyError::line($data));
        }
    }
}
