<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Prism\Prism\ValueObjects\Media\Media;

describe('creation', function (): void {
    it('can create from file ID', function (): void {
        $media = Media::fromFileId('file-id');

        expect($media->fileId())->toBe('file-id');
    });

    it('can create from a local path', function (): void {
        $media = Media::fromLocalPath('tests/Fixtures/diamond.png');

        expect($media->localPath())->toBe('tests/Fixtures/diamond.png');
        expect($media->mimeType())->toBe('image/png');
    });

    it('can create from a storage path', function (): void {
        Storage::fake();

        Storage::put('images/test-image.png', file_get_contents('tests/Fixtures/diamond.png'));

        $media = Media::fromStoragePath('images/test-image.png');

        expect($media->storagePath())->toBe('images/test-image.png');
        expect($media->mimeType())->toBe('image/png');
    });

    it('can create from a URL', function (): void {
        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->url())->toBe('https://prismphp.com/storage/diamond.png');
    });

    it('can create from raw content', function (): void {
        $media = Media::fromRawContent('raw-content', 'text/plain');

        expect($media->rawContent())->toBe('raw-content');
        expect($media->mimeType())->toBe('text/plain');
    });

    it('can create from base64', function (): void {
        $media = Media::fromBase64(base64_encode('content'), 'text/plain');

        expect($media->base64())->toBe(base64_encode('content'));
        expect($media->mimeType())->toBe('text/plain');
    });
});

describe('inspection', function (): void {
    test('isFile returns true for local path', function (): void {
        $media = Media::fromLocalPath('tests/Fixtures/diamond.png');

        expect($media->isFile())->toBeTrue();
    });

    test('isFile returns true for storage path', function (): void {
        Storage::fake();

        Storage::put('images/test-image.png', file_get_contents('tests/Fixtures/diamond.png'));

        $media = Media::fromStoragePath('images/test-image.png');

        expect($media->isFile())->toBeTrue();
    });

    test('isFile returns false for url', function (): void {
        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->isFile())->toBeFalse();
    });

    test('isUrl returns true for URL', function (): void {
        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->isUrl())->toBeTrue();
    });

    test('hasRawContent returns true for local path', function (): void {
        $media = Media::fromLocalPath('tests/Fixtures/diamond.png');

        expect($media->hasRawContent())->toBeTrue();
    });

    test('hasRawContent returns true for storage path', function (): void {
        Storage::fake();

        Storage::put('images/test-image.png', file_get_contents('tests/Fixtures/diamond.png'));

        $media = Media::fromStoragePath('images/test-image.png');

        expect($media->hasRawContent())->toBeTrue();
    });

    test('hasRawContent returns false for a url that was not fetched', function (): void {
        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->hasRawContent())->toBeFalse();
    });

    test('hasBase64 returns true for local path', function (): void {
        $media = Media::fromLocalPath('tests/Fixtures/diamond.png');

        expect($media->hasBase64())->toBeTrue();
    });

    test('hasBase64 returns true for storage path', function (): void {
        Storage::fake();

        Storage::put('images/test-image.png', file_get_contents('tests/Fixtures/diamond.png'));

        $media = Media::fromStoragePath('images/test-image.png');

        expect($media->hasBase64())->toBeTrue();
    });

    test('hasBase64 returns false for a url that was not fetched', function (): void {
        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->hasBase64())->toBeFalse();
    });
});

describe('conversion', function (): void {
    it('converts local path to rawContent', function (): void {
        $media = Media::fromLocalPath('tests/Fixtures/diamond.png');

        expect($media->rawContent())->toBe(file_get_contents('tests/Fixtures/diamond.png'));
    });

    it('converts storage path to rawContent', function (): void {
        Storage::fake();

        Storage::put('images/test-image.png', file_get_contents('tests/Fixtures/diamond.png'));

        $media = Media::fromStoragePath('images/test-image.png');

        expect($media->rawContent())->toBe(file_get_contents('tests/Fixtures/diamond.png'));
    });

    it('does not fetch a url when its content is read', function (): void {
        Http::fake();

        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect($media->rawContent())->toBeNull()
            ->and($media->base64())->toBeNull()
            ->and($media->mimeType())->toBeNull()
            ->and($media->toArray()['base64'])->toBeNull();

        Http::assertNothingSent();
    });

    it('refuses to make a resource from a url that was not fetched', function (): void {
        Http::fake();

        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png');

        expect(fn () => $media->resource())->toThrow(InvalidArgumentException::class, 'fetchUrlContent()');

        Http::assertNothingSent();
    });

    it('reads the content of a url after fetchUrlContent', function (): void {
        Http::fake([
            'https://prismphp.com/storage/diamond.png' => Http::response(file_get_contents('tests/Fixtures/diamond.png')),
        ])->preventStrayRequests();

        $media = Media::fromUrl('https://prismphp.com/storage/diamond.png')->fetchUrlContent();

        expect($media->hasRawContent())->toBeTrue()
            ->and($media->rawContent())->toBe(file_get_contents('tests/Fixtures/diamond.png'))
            ->and($media->base64())->toBe(base64_encode(file_get_contents('tests/Fixtures/diamond.png')))
            ->and($media->mimeType())->toBe('image/png')
            ->and($media->resource())->toBeResource();

        Http::assertSentCount(1);
    });

    it('uses the content it already has when there is also a url', function (): void {
        Http::fake();

        $media = new Media(url: 'https://prismphp.com/storage/diamond.png', base64: base64_encode('content'));

        expect($media->rawContent())->toBe('content')
            ->and(stream_get_contents($media->resource()))->toBe('content');

        Http::assertNothingSent();
    });

    it('converts base64 to rawContent', function (): void {
        $media = Media::fromBase64(base64_encode('content'), 'text/plain');

        expect($media->rawContent())->toBe('content');
    });

    it('converts rawContent to base64', function (): void {
        $media = Media::fromRawContent('content', 'text/plain');

        expect($media->base64())->toBe(base64_encode('content'));
    });
});
