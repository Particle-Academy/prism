<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Vertex\Concerns;

use Illuminate\Http\Client\Response;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\BodyError;

trait ValidatesResponse
{
    protected function validateResponse(Response $response): void
    {
        $data = $response->json();

        if (! $data || BodyError::endsReply($data)) {
            throw PrismException::providerResponseError('Vertex Error: '.BodyError::line($data, 'code'));
        }
    }
}
