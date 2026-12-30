<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Z\Maps;

use Prism\Prism\Enums\FinishReason;

class FinishReasonMap
{
    public static function map(string $reason): FinishReason
    {
        return match ($reason) {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length', 'model_context_window_exceeded' => FinishReason::Length,
            'content_filter', 'sensitive' => FinishReason::ContentFilter,
            default => FinishReason::Unknown,
        };
    }
}
