<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Handlers\Batch;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Batch\BatchJob;
use Prism\Prism\Providers\Anthropic\Concerns\HandlesBatchResponse;
use Prism\Prism\Support\RequestPath;

class Retrieve
{
    use HandlesBatchResponse;

    public function __construct(
        protected PendingRequest $client,
    ) {}

    public function handle(#[\SensitiveParameter] string $batchId): BatchJob
    {
        $response = $this->client->get('messages/batches/'.RequestPath::segment($batchId, 'batch id'));
        $data = $response->json();

        $this->handleResponseErrors($data);

        return self::mapBatchJob($data);
    }
}
