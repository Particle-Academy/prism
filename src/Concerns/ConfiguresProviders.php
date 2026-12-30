<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use BackedEnum;
use Prism\Prism\Enums\Provider as ProviderEnum;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Support\TraceArguments;
use Throwable;

trait ConfiguresProviders
{
    protected Provider $provider;

    protected string $providerKey;

    protected string $model;

    /**
     * @param  array<string, mixed>  $providerConfig
     */
    public function using(#[\SensitiveParameter] string|ProviderEnum $provider, #[\SensitiveParameter] string|BackedEnum $model = '', #[\SensitiveParameter] array $providerConfig = []): self
    {
        $this->providerKey = is_string($provider) ? $provider : $provider->value;

        $this->model = $model instanceof BackedEnum ? (string) $model->value : $model;

        return $this->usingProviderConfig($providerConfig);
    }

    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function usingProviderConfig(#[\SensitiveParameter] array $config): self
    {
        try {
            $this->provider = resolve(PrismManager::class)->resolve($this->providerKey, $config);

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function model(): string
    {
        return $this->model;
    }

    public function providerKey(): string
    {
        return $this->providerKey;
    }

    public function whenProvider(string|ProviderEnum $provider, callable $callback): self
    {
        try {
            $providerKey = is_string($provider) ? $provider : $provider->value;

            if ($this->providerKey() === $providerKey) {
                return $callback($this);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }
}
