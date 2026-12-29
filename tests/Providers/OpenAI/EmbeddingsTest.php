<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Embedding;
use Tests\Fixtures\FixtureResponse;

beforeEach(function (): void {
    config()->set('prism.providers.openai.api_key', env('OPENAI_API_KEY'));
});

it('returns embeddings from input', function (): void {
    FixtureResponse::fakeResponseSequence('v1/embeddings', 'openai/embeddings-input');

    $response = Prism::embeddings()
        ->using(Provider::OpenAI, 'text-embedding-ada-002')
        ->fromInput('The food was delicious and the waiter...')
        ->asEmbeddings();

    $embeddings = json_decode(
        file_get_contents('tests/Fixtures/openai/embeddings-input-1.json'),
        true
    );

    $embeddings = array_map(
        fn (array $item): Embedding => Embedding::fromArray($item['embedding']),
        data_get($embeddings, 'data')
    );

    expect($response->meta->model)->toContain('text-embedding-ada-002');

    expect($response->embeddings)->toBeArray();
    expect($response->embeddings[0]->embedding)->toBe($embeddings[0]->embedding);
    expect($response->usage->tokens)->toBe(8);
});

it('returns embeddings from file', function (): void {
    FixtureResponse::fakeResponseSequence('v1/embeddings', 'openai/embeddings-file');

    $response = Prism::embeddings()
        ->using(Provider::OpenAI, 'text-embedding-ada-002')
        ->fromFile('tests/Fixtures/test-embedding-file.md')
        ->asEmbeddings();

    $embeddings = json_decode(
        file_get_contents('tests/Fixtures/openai/embeddings-file-1.json'),
        true
    );

    $embeddings = array_map(
        fn (array $item): Embedding => Embedding::fromArray($item['embedding']),
        data_get($embeddings, 'data')
    );

    expect($response->embeddings)->toBeArray();
    expect($response->embeddings[0]->embedding)->toBe($embeddings[0]->embedding);
    expect($response->usage->tokens)->toBeNumeric();
});

it('works with multiple embeddings', function (): void {
    FixtureResponse::fakeResponseSequence('v1/embeddings', 'openai/embeddings-multiple-inputs');

    $response = Prism::embeddings()
        ->using(Provider::OpenAI, 'text-embedding-ada-002')
        ->fromArray([
            'The food was delicious.',
            'The drinks were not so good',
        ])
        ->asEmbeddings();

    $embeddings = json_decode(
        file_get_contents('tests/Fixtures/openai/embeddings-multiple-inputs-1.json'),
        true
    );

    $embeddings = array_map(
        fn (array $item): Embedding => Embedding::fromArray($item['embedding']),
        data_get($embeddings, 'data')
    );

    expect($response->embeddings)->toBeArray();
    expect($response->embeddings[0]->embedding)->toBe($embeddings[0]->embedding);
    expect($response->embeddings[1]->embedding)->toBe($embeddings[1]->embedding);
    expect($response->usage->tokens)->toBeNumeric();
});

it('allows setting provider options like dimensions', function (): void {
    FixtureResponse::fakeResponseSequence('v1/embeddings', 'openai/embeddings-with-dimensions');

    $model = 'text-embedding-3-small';
    $input = 'The food was delicious and the waiter...';

    $response = Prism::embeddings()
        ->using(Provider::OpenAI, $model)
        ->withProviderOptions([
            'dimensions' => 256,
        ])
        ->fromInput($input)
        ->asEmbeddings();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.openai.com/v1/embeddings'
        && $request['model'] === $model
        && $request['input'] === [$input]
        && $request['dimensions'] === 256);

    $embeddings = json_decode(
        file_get_contents('tests/Fixtures/openai/embeddings-with-dimensions-1.json'),
        true
    );
    $embedding = Embedding::fromArray(data_get($embeddings, 'data.0.embedding'));

    expect($response->embeddings)->toBeArray();
    expect($response->embeddings[0]->embedding)->toBe($embedding->embedding);
    expect($response->usage->tokens)->toBeNumeric();
});

it('decodes base64 embeddings', function (): void {
    // 1.0, -2.0 and 0.5 as little endian 32 bit floats
    Http::fake([
        'v1/embeddings' => Http::response([
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => 'AACAPwAAAMAAAAA/']],
            'model' => 'text-embedding-3-small',
            'usage' => ['prompt_tokens' => 2, 'total_tokens' => 2],
        ]),
    ])->preventStrayRequests();

    $response = Prism::embeddings()
        ->using(Provider::OpenAI, 'text-embedding-3-small')
        ->withProviderOptions(['encoding_format' => 'base64'])
        ->fromInput('Hello')
        ->asEmbeddings();

    Http::assertSent(fn ($request): bool => $request['encoding_format'] === 'base64');

    expect($response->embeddings[0]->embedding)->toBe([1.0, -2.0, 0.5]);
});

it('throws a PrismException for a base64 embedding it can not decode', function (string $embedding): void {
    Http::fake([
        'v1/embeddings' => Http::response([
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => $embedding]],
            'model' => 'text-embedding-3-small',
        ]),
    ])->preventStrayRequests();

    Prism::embeddings()
        ->using(Provider::OpenAI, 'text-embedding-3-small')
        ->withProviderOptions(['encoding_format' => 'base64'])
        ->fromInput('Hello')
        ->asEmbeddings();
})->with([
    'not base64' => ['%%%'],
    'an incomplete float' => ['AACA'],
    'empty' => [''],
])->throws(PrismException::class);
