<?php

declare(strict_types=1);

namespace Prism\Prism\Files;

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

    public function upload(string $content, string $filename, ?string $mimeType = null): FileData
    {
        try {
            $request = $this->toUploadRequest($content, $filename, $mimeType);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): FileData => $this->provider->uploadFile($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function list(?int $limit = null, ?string $afterId = null, ?string $beforeId = null): FileListResult
    {
        try {
            $request = $this->toListRequest($limit, $afterId, $beforeId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): FileListResult => $this->provider->listFiles($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function getMetadata(#[\SensitiveParameter] string $fileId): FileData
    {
        try {
            $request = $this->toGetMetadataRequest($fileId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): FileData => $this->provider->getFileMetadata($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function delete(#[\SensitiveParameter] string $fileId): DeleteFileResult
    {
        try {
            $request = $this->toDeleteRequest($fileId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): DeleteFileResult => $this->provider->deleteFile($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function download(#[\SensitiveParameter] string $fileId): string
    {
        try {
            $request = $this->toDownloadRequest($fileId);

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): string => $this->provider->downloadFile($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException('', $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function toUploadRequest(string $content, string $filename, ?string $mimeType = null): UploadFileRequest
    {
        return (new UploadFileRequest(
            filename: $filename,
            content: $content,
            mimeType: $mimeType,
        ))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toListRequest(?int $limit = null, ?string $afterId = null, ?string $beforeId = null): ListFilesRequest
    {
        return (new ListFilesRequest(
            limit: $limit,
            afterId: $afterId,
            beforeId: $beforeId,
        ))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toGetMetadataRequest(#[\SensitiveParameter] string $fileId): GetFileMetadataRequest
    {
        return (new GetFileMetadataRequest(fileId: $fileId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toDeleteRequest(#[\SensitiveParameter] string $fileId): DeleteFileRequest
    {
        return (new DeleteFileRequest(fileId: $fileId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }

    public function toDownloadRequest(#[\SensitiveParameter] string $fileId): DownloadFileRequest
    {
        return (new DownloadFileRequest(fileId: $fileId))
            ->withClientOptions($this->clientOptions)
            ->withClientRetry(...$this->clientRetry)
            ->withProviderOptions($this->providerOptions);
    }
}
