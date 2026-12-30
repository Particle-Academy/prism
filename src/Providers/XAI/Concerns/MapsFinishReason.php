<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\XAI\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\XAI\Maps\FinishReasonMap;
use Prism\Prism\Support\FinishReasonText;

trait MapsFinishReason
{
    /**
     * A whole reply that holds a call runs it even without a finish reason: the
     * reply is complete, and only the reason is missing. Missing, null and an
     * empty text are no reason. Any other value that is no text is an unknown
     * one.
     *
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        $reason = data_get($data, 'choices.0.finish_reason');

        if (in_array($reason, [null, ''], true) && ! empty(data_get($data, 'choices.0.message.tool_calls'))) {
            return FinishReasonMap::map('tool_calls');
        }

        return FinishReasonMap::map(FinishReasonText::of($reason) ?? '');
    }
}
