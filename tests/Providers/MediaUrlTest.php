<?php

declare(strict_types=1);

namespace Tests\Providers;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Prism\Prism\Contracts\ProviderMediaMapper;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Anthropic;
use Prism\Prism\Providers\DeepSeek;
use Prism\Prism\Providers\Gemini;
use Prism\Prism\Providers\Groq;
use Prism\Prism\Providers\Mistral;
use Prism\Prism\Providers\OpenAI;
use Prism\Prism\Providers\OpenRouter;
use Prism\Prism\Providers\Perplexity;
use Prism\Prism\Providers\XAI;
use Prism\Prism\Providers\Z;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Video;

it('passes a url on as it is, without fetching it or sending an empty mime type', function (ProviderMediaMapper $mapper, array $payload): void {
    Http::fake();

    expect($mapper->toPayload())->toBe($payload);

    Http::assertNothingSent();
})->with([
    'anthropic image' => fn (): array => [
        new Anthropic\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a']],
    ],
    'anthropic document' => fn (): array => [
        new Anthropic\Maps\DocumentMapper(Document::fromUrl('https://example.com/a')),
        ['type' => 'document', 'source' => ['type' => 'url', 'url' => 'https://example.com/a']],
    ],
    'deepseek image' => fn (): array => [
        new DeepSeek\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'gemini file uri' => fn (): array => [
        new Gemini\Maps\DocumentMapper(Document::fromUrl('https://generativelanguage.googleapis.com/v1beta/files/abc')),
        ['file_data' => ['file_uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc']],
    ],
    'gemini youtube url' => fn (): array => [
        new Gemini\Maps\AudioVideoMapper(Video::fromUrl('https://www.youtube.com/watch?v=abc')),
        ['file_data' => ['file_uri' => 'https://www.youtube.com/watch?v=abc']],
    ],
    'groq image' => fn (): array => [
        new Groq\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'mistral image' => fn (): array => [
        new Mistral\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'mistral document' => fn (): array => [
        new Mistral\Maps\DocumentMapper(Document::fromUrl('https://example.com/a')),
        ['type' => 'document_url', 'document_url' => 'https://example.com/a'],
    ],
    'openai image' => fn (): array => [
        new OpenAI\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'input_image', 'image_url' => 'https://example.com/a'],
    ],
    'openai document' => fn (): array => [
        new OpenAI\Maps\DocumentMapper(Document::fromUrl('https://example.com/a')),
        ['type' => 'input_file', 'file_url' => 'https://example.com/a'],
    ],
    'openrouter image' => fn (): array => [
        new OpenRouter\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'openrouter document' => fn (): array => [
        new OpenRouter\Maps\DocumentMapper(Document::fromUrl('https://example.com/a')),
        ['type' => 'file', 'file' => ['filename' => 'document', 'file_data' => 'https://example.com/a']],
    ],
    'openrouter video' => fn (): array => [
        new OpenRouter\Maps\VideoMapper(Video::fromUrl('https://example.com/a')),
        ['type' => 'video_url', 'video_url' => ['url' => 'https://example.com/a']],
    ],
    'perplexity image' => fn (): array => [
        new Perplexity\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'perplexity document' => fn (): array => [
        new Perplexity\Maps\DocumentMapper(Document::fromUrl('https://example.com/a')),
        ['type' => 'file_url', 'file_url' => ['url' => 'https://example.com/a']],
    ],
    'xai image' => fn (): array => [
        new XAI\Maps\ImageMapper(Image::fromUrl('https://example.com/a')),
        ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a']],
    ],
    'z document' => fn (): array => [
        new Z\Maps\DocumentMapper(Document::fromUrl('https://example.com/a'), Z\Enums\DocumentType::FileUrl),
        ['type' => 'file_url', 'file_url' => ['url' => 'https://example.com/a']],
    ],
]);

it('refuses to transcribe a url that was not fetched', function (string $provider): void {
    config()->set("prism.providers.{$provider}.api_key", 'fake-key');
    Http::fake();

    expect(fn () => Prism::audio()
        ->using($provider, 'some-model')
        ->withInput(Audio::fromUrl('https://example.com/a.mp3'))
        ->asText())
        ->toThrow(InvalidArgumentException::class, 'fetchUrlContent()');

    Http::assertNothingSent();
})->with(['openai', 'groq', 'mistral', 'elevenlabs']);

it('refuses to edit an image by a url that was not fetched', function (): void {
    config()->set('prism.providers.openai.api_key', 'fake-key');
    Http::fake();

    expect(fn () => Prism::image()
        ->using('openai', 'gpt-image-1')
        ->withPrompt('Make it blue', [Image::fromUrl('https://example.com/a.png')])
        ->generate())
        ->toThrow(InvalidArgumentException::class, 'fetchUrlContent()');

    Http::assertNothingSent();
});
