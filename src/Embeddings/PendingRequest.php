<?php

declare(strict_types=1);

namespace Prism\Prism\Embeddings;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Concerns\ConfiguresClient;
use Prism\Prism\Concerns\ConfiguresProviders;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Concerns\HasTelemetryMetadata;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Media\Video;
use Throwable;

class PendingRequest
{
    use ConfiguresClient;
    use ConfiguresProviders;
    use HasProviderOptions;
    use HasTelemetryMetadata;

    /** @var array<Content> */
    protected array $contents = [];

    public function fromInput(string $input): self
    {
        $this->contents[] = Content::make([$input]);

        return $this;
    }

    /**
     * @param  array<string>  $inputs
     */
    public function fromArray(array $inputs): self
    {
        try {
            foreach ($inputs as $input) {
                $this->fromInput($input);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function fromFile(string $path): self
    {
        try {
            if (! is_file($path)) {
                throw new PrismException(sprintf('%s is not a valid file', $path));
            }

            $contents = file_get_contents($path);

            if ($contents === false) {
                throw new PrismException(sprintf('%s contents could not be read', $path));
            }

            return $this->fromInput($contents);
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * Add an image for embedding generation.
     *
     * Note: Not all providers support image embeddings. Check the provider's
     * documentation to ensure the model you're using supports image input.
     * Common providers that support image embeddings include CLIP-based models
     * and multimodal embedding models like BGE-VL.
     */
    public function fromImage(Image $image): self
    {
        $this->contents[] = Content::make([$image]);

        return $this;
    }

    /**
     * @param  array<Image>  $images
     */
    public function fromImages(array $images): self
    {
        try {
            foreach ($images as $image) {
                $this->fromImage($image);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function fromAudio(Audio $audio): self
    {
        $this->contents[] = Content::make([$audio]);

        return $this;
    }

    /**
     * @param  array<Audio>  $audios
     */
    public function fromAudios(array $audios): self
    {
        try {
            foreach ($audios as $audio) {
                $this->fromAudio($audio);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function fromVideo(Video $video): self
    {
        $this->contents[] = Content::make([$video]);

        return $this;
    }

    /**
     * @param  array<Video>  $videos
     */
    public function fromVideos(array $videos): self
    {
        try {
            foreach ($videos as $video) {
                $this->fromVideo($video);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    public function fromDocument(Document $document): self
    {
        $this->contents[] = Content::make([$document]);

        return $this;
    }

    /**
     * @param  array<Document>  $documents
     */
    public function fromDocuments(array $documents): self
    {
        try {
            foreach ($documents as $document) {
                $this->fromDocument($document);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @param  array<int, Media|Text|string>  $parts
     */
    public function fromContent(array $parts): self
    {
        try {
            $this->contents[] = Content::make($parts);

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @param  array<int, array<int, Media|Text|string>>  $contents
     */
    public function fromContents(array $contents): self
    {
        try {
            foreach ($contents as $content) {
                $this->fromContent($content);
            }

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @deprecated Use `asEmbeddings` instead.
     */
    public function generate(): Response
    {
        return $this->asEmbeddings();
    }

    public function asEmbeddings(): Response
    {
        try {
            if ($this->contents === []) {
                throw new PrismException('Embeddings input is required (text, images, audio, video, documents, or content parts)');
            }

            $request = $this->toRequest();

            $context = Telemetry::start(TelemetryOperation::Embeddings, $this->providerKey(), $request->model(), $request, $this->telemetryUserId, $this->telemetrySessionId);

            try {
                $response = ConnectionErrors::replaceFrom(class_basename($this->provider), fn (): Response => $this->provider->embeddings($request));

                Telemetry::completed($context, $response);

                return $response;
            } catch (RequestException $e) {
                Telemetry::failed($context, $e);

                TraceArguments::fromThrown(fn (): never => $this->provider->handleRequestException($request->model(), $e));
            } finally {
                Telemetry::end($context);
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
            clientOptions: $this->clientOptions,
            clientRetry: $this->clientRetry,
            providerOptions: $this->providerOptions,
            contents: $this->contents,
        );
    }
}
