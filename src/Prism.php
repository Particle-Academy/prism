<?php

declare(strict_types=1);

namespace Prism\Prism;

use Closure;
use Illuminate\Support\Traits\Macroable;
use Prism\Prism\Audio\PendingRequest as PendingAudioRequest;
use Prism\Prism\Embeddings\PendingRequest as PendingEmbeddingRequest;
use Prism\Prism\Images\PendingRequest as PendingImageRequest;
use Prism\Prism\Moderation\PendingRequest as PendingModerationRequest;
use Prism\Prism\Structured\PendingRequest as PendingStructuredRequest;
use Prism\Prism\Support\ToolErrorHandler;
use Prism\Prism\Text\PendingRequest as PendingTextRequest;
use Throwable;

class Prism
{
    use Macroable;

    /**
     * Decide what the model is told when a tool fails. Call it in the boot() method
     * of a service provider, so that every process has the handler.
     *
     * @param  (Closure(Throwable, Tool, array<int|string, mixed>): string)|null  $handler
     */
    public static function handleToolErrorsUsing(?Closure $handler): void
    {
        ToolErrorHandler::register($handler);
    }

    public function text(): PendingTextRequest
    {
        return new PendingTextRequest;
    }

    public function structured(): PendingStructuredRequest
    {
        return new PendingStructuredRequest;
    }

    public function embeddings(): PendingEmbeddingRequest
    {
        return new PendingEmbeddingRequest;
    }

    public function image(): PendingImageRequest
    {
        return new PendingImageRequest;
    }

    public function audio(): PendingAudioRequest
    {
        return new PendingAudioRequest;
    }

    public function moderation(): PendingModerationRequest
    {
        return new PendingModerationRequest;
    }
}
