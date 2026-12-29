<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\XAI\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\XAI\Maps\FinishReasonMap;

trait MapsFinishReason
{
    /**
     * A whole reply that holds a call runs it even without a finish reason: the
     * reply is complete, and only the reason is missing.
     *
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        return empty(data_get($data, 'choices.0.finish_reason', ''))
            ? (empty(data_get($data, 'choices.0.message.tool_calls', []))
                ? FinishReasonMap::map('')
                : FinishReasonMap::map('tool_calls'))
            : FinishReasonMap::map(data_get($data, 'choices.0.finish_reason', ''));
    }
}
