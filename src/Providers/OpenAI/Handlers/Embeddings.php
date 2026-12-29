<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Embeddings\Request;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAI\Concerns\ProcessRateLimits;
use Prism\Prism\Providers\OpenAI\Concerns\ValidatesResponse;
use Prism\Prism\ValueObjects\Embedding;
use Prism\Prism\ValueObjects\EmbeddingsUsage;
use Prism\Prism\ValueObjects\Meta;

class Embeddings
{
    use ProcessRateLimits;
    use ValidatesResponse;

    public function __construct(protected PendingRequest $client) {}

    public function handle(Request $request): EmbeddingsResponse
    {
        $response = $this->sendRequest($request);

        $this->validateResponse($response);

        $data = $response->json();

        return new EmbeddingsResponse(
            embeddings: array_map(fn (array $item): Embedding => $this->mapEmbedding($item['embedding']), data_get($data, 'data', [])),
            usage: new EmbeddingsUsage(data_get($data, 'usage.total_tokens')),
            meta: new Meta(
                id: '',
                model: data_get($data, 'model', ''),
                rateLimits: $this->processRateLimits($response),
            ),
            raw: $data,
        );
    }

    /**
     * With `encoding_format: base64` the vector is a string of little endian 32 bit floats.
     *
     * @param  string|array<int, int|string|float>  $embedding
     *
     * @throws PrismException
     */
    protected function mapEmbedding(string|array $embedding): Embedding
    {
        if (is_array($embedding)) {
            return Embedding::fromArray($embedding);
        }

        $bytes = base64_decode($embedding, true);

        if ($bytes === false || $bytes === '' || strlen($bytes) % 4 !== 0) {
            throw new PrismException('OpenAI returned an embedding that is not valid base64 encoded floats');
        }

        return Embedding::fromArray(array_values(unpack('g*', $bytes) ?: []));
    }

    protected function sendRequest(Request $request): Response
    {
        /** @var Response $response */
        $response = $this->client->post(
            'embeddings',
            [
                'model' => $request->model(),
                'input' => $request->inputs(),
                ...($request->providerOptions() ?? []),
            ]
        );

        return $response;
    }
}
