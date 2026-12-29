<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Maps;

use JsonException;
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
            arguments: static::arguments(data_get($toolCall, 'function.arguments')),
        ), $toolCalls);
    }

    /**
     * The model writes the arguments, so they are not always a JSON object.
     * What cannot be read is kept under `raw`: the tool reports it to the model
     * as a validation error, and the model can try again.
     *
     * @return array<array-key, mixed>
     */
    protected static function arguments(mixed $arguments): array
    {
        $raw = is_string($arguments) ? $arguments : (string) json_encode($arguments);
        $decoded = json_decode($raw, true);

        try {
            /** @var array<int|string, mixed> $read A string in a string: some services encode the arguments twice. */
            $read = (new ToolCall('', '', trim(is_string($decoded) ? $decoded : $raw)))->arguments();
        } catch (JsonException) {
            return ['raw' => $raw];
        }

        return $read !== [] && array_is_list($read) ? ['raw' => $raw] : $read;
    }
}
