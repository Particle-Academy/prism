<?php

namespace Prism\Prism\Contracts;

use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Media\Media;

abstract class ProviderMediaMapper
{
    public function __construct(public readonly Media $media)
    {
        $this->runValidation();
    }

    abstract public function toPayload(): mixed;

    abstract protected function provider(): string|Provider;

    abstract protected function validateMedia(): bool;

    protected function runValidation(): void
    {
        if ($this->validateMedia() === false) {
            $providerName = $this->provider() instanceof Provider ? $this->provider()->value : $this->provider();

            if ($this->media->isUrl() && ! $this->media->hasRawContent()) {
                throw new PrismException("The $providerName provider cannot take this media by URL. Call fetchUrlContent() on it first to send its content.");
            }

            $calledClass = static::class;

            throw new PrismException("The $providerName provider does not support the mediums available in the provided `$calledClass`. Please consult the Prism documentation for more information on which mediums the $providerName provider supports.");
        }
    }
}
