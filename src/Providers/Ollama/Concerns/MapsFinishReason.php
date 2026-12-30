<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Ollama\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\Ollama\Maps\FinishReasonMap;
use Prism\Prism\Support\FinishReasonText;

trait MapsFinishReason
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function mapFinishReason(array $data): FinishReason
    {
        return FinishReasonMap::map(FinishReasonText::of(data_get($data, 'done_reason')) ?? '');
    }

    protected function isToolCallFinish(FinishReason $finishReason): bool
    {
        return in_array($finishReason, [FinishReason::Stop, FinishReason::ToolCalls], true);
    }
}
