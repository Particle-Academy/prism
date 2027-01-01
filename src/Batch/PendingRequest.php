<?php

declare(strict_types=1);

namespace Prism\Prism\Batch;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\ConfiguresClient;
use Prism\Prism\Concerns\ConfiguresProviders;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\TraceArguments;
use Throwable;

class PendingRequest
{
    use ConfiguresClient;
    use ConfiguresProviders;
    use HasProviderOptions;

    /**
     * @param  BatchRequestItem[]|null  $items
     */
    public function create(?array $items = null, ?string $inputFileId = null): BatchJob
    {
        try {
            $request = $this->toCreateRequest($items, $inputFileId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): BatchJob => $this->provider->batch($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function retrieve(#[\SensitiveParameter] string $batchId): BatchJob
    {
        try {
            $request = $this->toRetrieveRequest($batchId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): BatchJob => $this->provider->retrieveBatch($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function list(?int $limit = null, ?string $afterId = null, ?string $beforeId = null): BatchListResult
    {
        try {
            $request = $this->toListRequest($limit, $afterId, $beforeId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): BatchListResult => $this->provider->listBatches($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @return BatchResultItem[]
     */
    public function getResults(#[\SensitiveParameter] string $batchId): array
    {
        try {
            $request = $this->toGetResultsRequest($batchId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): array => $this->provider->getBatchResults($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function cancel(#[\SensitiveParameter] string $batchId): BatchJob
    {
        try {
            $request = $this->toCancelRequest($batchId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): BatchJob => $this->provider->cancelBatch($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @param  BatchRequestItem[]|null  $items
     */
    public function toCreateRequest(?array $items = null, ?string $inputFileId = null): BatchRequest
    {
        return (new BatchRequest(
            items: $items,
            inputFileId: $inputFileId,
        ))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toRetrieveRequest(#[\SensitiveParameter] string $batchId): RetrieveBatchRequest
    {
        return (new RetrieveBatchRequest(batchId: $batchId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toListRequest(?int $limit = null, ?string $afterId = null, ?string $beforeId = null): ListBatchesRequest
    {
        return (new ListBatchesRequest(
            limit: $limit,
            afterId: $afterId,
            beforeId: $beforeId,
        ))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toGetResultsRequest(#[\SensitiveParameter] string $batchId): GetBatchResultsRequest
    {
        return (new GetBatchResultsRequest(batchId: $batchId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toCancelRequest(#[\SensitiveParameter] string $batchId): CancelBatchRequest
    {
        return (new CancelBatchRequest(batchId: $batchId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }
}
