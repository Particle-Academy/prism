<?php

declare(strict_types=1);

namespace Prism\Prism\Moderation;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\ConfiguresClient;
use Prism\Prism\Concerns\ConfiguresProviders;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\ValueObjects\Media\Image;
use Throwable;

class PendingRequest
{
    use ConfiguresClient;
    use ConfiguresProviders;
    use HasProviderOptions;

    /** @var array<string|Image> */
    protected array $inputs = [];

    /**
     * @param  string|Image|array<int, mixed>  ...$inputs
     */
    public function withInput(string|Image|array ...$inputs): self
    {
        try {
            foreach ($inputs as $input) {
                if (is_array($input)) {
                    foreach ($input as $item) {
                        if (! is_string($item) && ! $item instanceof Image) {
                            throw new PrismException('Array items must be strings or Image instances');
                        }
                        $this->inputs[] = $item;
                    }
                } else {
                    $this->inputs[] = $input;
                }
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function asModeration(): Response
    {
        try {
            if ($this->inputs === []) {
                throw new PrismException('Moderation input is required');
            }

            $request = $this->toRequest();

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): Response => $this->provider->moderation($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    protected function toRequest(): Request
    {
        return new Request(
            model: $this->model,
            providerKey: $this->providerKey(),
            inputs: $this->inputs,
            clientOptions: $this->clientOptions,
            clientRetry: $this->clientRetry,
            providerOptions: $this->providerOptions
        );
    }
}
