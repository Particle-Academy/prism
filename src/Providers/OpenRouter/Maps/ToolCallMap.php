<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Maps;

use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\ToolCall;
use stdClass;

class ToolCallMap
{
    /**
     * @param  array<int, mixed>  $toolCalls
     * @return array<int, ToolCall>
     */
    public static function map(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            id: ToolCallIds::receivedId(data_get($toolCall, 'id')),
            name: ToolCallIds::receivedName($toolCall['function']['name'] ?? null),
            arguments: self::decodedOnce($toolCall['function']['arguments'] ?? ''),
        ), $toolCalls);
    }

    /**
     * Some models behind OpenRouter encode the arguments twice: a JSON string
     * that holds the JSON object. That object's text is returned. Anything
     * else is returned as received, so arguments that are not an object are
     * still refused.
     */
    public static function decodedOnce(mixed $arguments): mixed
    {
        if (! is_string($arguments)) {
            return $arguments;
        }

        $inner = json_decode($arguments, true);

        if (! is_string($inner)) {
            return $arguments;
        }

        return json_decode($inner) instanceof stdClass ? $inner : $arguments;
    }
}
