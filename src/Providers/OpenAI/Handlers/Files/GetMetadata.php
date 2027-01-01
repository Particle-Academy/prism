<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Handlers\Files;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Files\FileData;
use Prism\Prism\Files\GetFileMetadataRequest;
use Prism\Prism\Providers\OpenAI\Concerns\HandlesFileResponse;
use Prism\Prism\Support\RequestPath;

/**
 * @see https://developers.openai.com/api/reference/resources/files/methods/retrieve
 */
class GetMetadata
{
    use HandlesFileResponse;

    public function __construct(
        protected PendingRequest $client,
    ) {}

    public function handle(GetFileMetadataRequest $request): FileData
    {
        $response = $this->client->get('files/'.RequestPath::segment($request->fileId, 'file id'));

        $data = $response->json();
        $this->handleResponseErrors($data);

        return self::mapFileData($data);
    }
}
