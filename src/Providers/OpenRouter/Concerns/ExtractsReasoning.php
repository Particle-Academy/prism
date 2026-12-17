<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Concerns;

use Illuminate\Support\Arr;
use Prism\Prism\Support\Json;

trait ExtractsReasoning
{
    /** The last reply's body, read for what is stored to be replayed. */
    protected string $replyBody = '';

    /**
     * `reasoning_details` is replayed, so it is read from the reply with its
     * empty objects kept: `{}` goes back as `{}`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractReasoning(array $data): array
    {
        $replayed = data_get(Json::replyBody($this->replyBody), 'choices.0.message.reasoning_details');

        return Arr::whereNotNull([
            'reasoning' => data_get($data, 'choices.0.message.reasoning'),
            'reasoning_details' => is_array($replayed) ? $replayed : data_get($data, 'choices.0.message.reasoning_details'),
        ]);
    }
}
