<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Prism\Prism\Support\CacheMarkLedger;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\SameOriginRedirects;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

trait InitializesClient
{
    protected function baseClient(): PendingRequest
    {
        $timeout = (int) config('prism.request_timeout');

        return Http::withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request)
            ->withResponseMiddleware(fn (ResponseInterface $response): ResponseInterface => $response)
            ->withMiddleware(SameOriginRedirects::middleware())
            ->withMiddleware(StreamDeadline::middleware())
            // Hands each request's dropped cache marks to the call's hook before it goes out.
            ->withMiddleware(CacheMarkLedger::middleware())
            // Recorded so the stream deadline can tell a caller's timeout from this default.
            ->withOptions([StreamDeadline::DEFAULT_TIMEOUT_OPTION => $timeout])
            ->timeout($timeout)
            ->connectTimeout($timeout)
            ->throw();
    }
}
