<?php

namespace Prism\Prism\Concerns;

use Prism\Prism\Support\TraceArguments;
use Throwable;

trait HasProviderOptions
{
    /** @var array<string, mixed> */
    protected array $providerOptions = [];

    /**
     * @param  array<string, mixed>  $options
     */
    public function withProviderOptions(array $options = []): self
    {
        $this->providerOptions = $options;

        return $this;
    }

    public function providerOptions(?string $valuePath = null, mixed $default = null): mixed
    {
        try {
            if ($valuePath === null) {
                return $this->providerOptions;
            }

            return data_get($this->providerOptions, $valuePath, $default);
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }
}
