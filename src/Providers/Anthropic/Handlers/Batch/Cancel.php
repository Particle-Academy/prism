<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Handlers\Batch;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Batch\BatchJob;
use Prism\Prism\Providers\Anthropic\Concerns\HandlesBatchResponse;
use Prism\Prism\Support\RequestPath;

/**
 * @see https://platform.claude.com/docs/en/api/beta/messages/batches/cancel
 */
class Cancel
{
    use HandlesBatchResponse;

    public function __construct(
        protected PendingRequest $client,
    ) {}

    public function handle(#[\SensitiveParameter] string $batchId): BatchJob
    {
        $response = $this->client->post('messages/batches/'.RequestPath::segment($batchId, 'batch id').'/cancel');
        $data = $response->json();
        $this->handleResponseErrors($data);

        return self::mapBatchJob($data);
    }
}
