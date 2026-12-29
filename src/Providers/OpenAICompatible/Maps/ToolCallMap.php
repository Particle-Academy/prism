<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Maps;

use Prism\Prism\Streaming\EventID;
use Prism\Prism\ValueObjects\ToolCall;

class ToolCallMap
{
    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<int, ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            // Some services leave the id out. The result needs one to refer to.
            id: data_get($toolCall, 'id') ?: EventID::generate('call'),
            name: data_get($toolCall, 'function.name'),
            arguments: data_get($toolCall, 'function.arguments') ?? [],
        ), $toolCalls);
    }
}
