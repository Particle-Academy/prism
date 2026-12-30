<?php

declare(strict_types=1);

namespace Prism\Prism\Audio;

use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Prism\Prism\Concerns\ConfiguresClient;
use Prism\Prism\Concerns\ConfiguresModels;
use Prism\Prism\Concerns\ConfiguresProviders;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\ValueObjects\Media\Audio;
use Throwable;

class PendingRequest
{
    use ConfiguresClient;
    use ConfiguresModels;
    use ConfiguresProviders;
    use HasProviderOptions;

    protected string|Audio|int $input;

    protected string $voice;

    public function withInput(string|Audio|int $input): self
    {
        $this->input = $input;

        return $this;
    }

    public function withVoice(string $voice): self
    {
        $this->voice = $voice;

        return $this;
    }

    public function asAudio(): AudioResponse
    {
        try {
            $request = $this->toTextToSpeechRequest();

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): AudioResponse => $this->provider->textToSpeech($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function asText(): TextResponse
    {
        try {
            $request = $this->toSpeechToTextRequest();

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): TextResponse => $this->provider->speechToText($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function asTextProviderId(): ProviderIdResponse
    {
        try {
            $request = $this->toSpeechToTextRequest();

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): ProviderIdResponse => $this->provider->speechToTextProviderId($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function asTextAsync(): TextResponse
    {
        try {
            $request = $this->toSpeechToTextAsyncRequest();

            try {
                return ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): TextResponse => $this->provider->speechToTextAsync($request));
            } catch (RequestException $e) {
                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            }
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function toTextToSpeechRequest(): TextToSpeechRequest
    {
        try {
            if (! is_string($this->input)) {
                throw new InvalidArgumentException('Text-to-speech requires string input');
            }

            return new TextToSpeechRequest(
                model: $this->model,
                providerKey: $this->providerKey(),
                input: $this->input,
                voice: $this->voice,
                clientOptions: $this->clientOptions,
                clientRetry: $this->clientRetry,
                providerOptions: $this->providerOptions,
            );
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function toSpeechToTextRequest(): SpeechToTextRequest
    {
        try {
            if (! ($this->input instanceof Audio)) {
                throw new InvalidArgumentException('Speech-to-text requires Audio input');
            }

            return new SpeechToTextRequest(
                model: $this->model,
                providerKey: $this->providerKey(),
                input: $this->input,
                clientOptions: $this->clientOptions,
                clientRetry: $this->clientRetry,
                providerOptions: $this->providerOptions,
            );
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    protected function toSpeechToTextAsyncRequest(): SpeechToTextAsyncRequest
    {
        if (! is_string($this->input) && ! is_int($this->input)) {
            throw new InvalidArgumentException('Async speech-to-text requires the input be the Provider ID as a string or integer');
        }

        return new SpeechToTextAsyncRequest(
            model: $this->model,
            providerKey: $this->providerKey(),
            input: $this->input,
            clientOptions: $this->clientOptions,
            clientRetry: $this->clientRetry,
            providerOptions: $this->providerOptions,
        );
    }
}
