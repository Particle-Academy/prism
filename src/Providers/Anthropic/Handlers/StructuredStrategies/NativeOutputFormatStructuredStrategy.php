<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies;

use Illuminate\Http\Client\Response as HttpResponse;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Structured\Response as PrismResponse;

class NativeOutputFormatStructuredStrategy extends AnthropicStructuredStrategy
{
    public function appendMessages(): void {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function mutatePayload(array $payload): array
    {
        $schemaArray = $this->request->schema()->toArray();

        $payload['output_config'] = array_merge($payload['output_config'] ?? [], [
            'format' => [
                'type' => 'json_schema',
                'schema' => $schemaArray,
            ],
        ]);

        return $payload;
    }

    public function mutateResponse(HttpResponse $httpResponse, PrismResponse $prismResponse): PrismResponse
    {
        $text = $this->documentText($httpResponse);
        $document = json_decode($text, associative: true);
        $structured = is_array($document) ? $document : [];

        return new PrismResponse(
            steps: $prismResponse->steps,
            // A step with an empty document is read again from its text.
            text: $document === [] && $prismResponse->finishReason === FinishReason::Stop ? $text : '',
            structured: $structured,
            finishReason: $prismResponse->finishReason,
            usage: $prismResponse->usage,
            meta: $prismResponse->meta,
            additionalContent: $prismResponse->additionalContent
        );
    }

    public function refuseWithoutDocument(HttpResponse $httpResponse, PrismResponse $prismResponse): void
    {
        $text = $this->documentText($httpResponse);

        if ($prismResponse->finishReason === FinishReason::Stop && ! is_array(json_decode($text, associative: true))) {
            throw PrismStructuredDecodingException::make($text);
        }
    }

    /**
     * Claude can write text around a server tool call, in blocks of its own, so
     * the JSON is in the last text block. It can also write the JSON in several
     * blocks, with thinking between them: then only all of them together are it.
     * An empty document after one that holds something answers nothing: the
     * texts together are no JSON then, and the reply is refused.
     *
     * @link https://platform.claude.com/docs/en/build-with-claude/structured-outputs#considerations
     */
    protected function documentText(HttpResponse $httpResponse): string
    {
        $texts = [];

        foreach ($httpResponse->json('content') ?? [] as $content) {
            if (data_get($content, 'type') === 'text') {
                $texts[] = (string) data_get($content, 'text', '');
            }
        }

        $last = $texts === [] ? '' : $texts[count($texts) - 1];

        $document = json_decode($last, associative: true);

        return is_array($document) && ($document !== [] || ! $this->holdsDocument(array_slice($texts, 0, -1)))
            ? $last
            : implode('', $texts);
    }

    /**
     * @param  list<string>  $texts
     */
    protected function holdsDocument(array $texts): bool
    {
        foreach ([...$texts, implode('', $texts)] as $text) {
            $document = json_decode($text, associative: true);

            if (is_array($document) && $document !== []) {
                return true;
            }
        }

        return false;
    }

    protected function checkStrategySupport(): void
    {
        if ($this->request->providerOptions('citations') === true) {
            throw new PrismException(
                'Citations are not supported with native output_format. Please disable citations or use a different structured output strategy.'
            );
        }
    }
}
