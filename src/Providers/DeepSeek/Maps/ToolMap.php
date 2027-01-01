<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\DeepSeek\Maps;

use Prism\Prism\Tool;

class ToolMap
{
    /**
     * @param  Tool[]  $tools
     * @return array<string, mixed>
     */
    public static function Map(array $tools): array
    {
        return array_map(function (Tool $tool): array {
            $strict = (bool) $tool->providerOptions('strict');

            return [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    ...$strict ? ['strict' => true] : [],
                    ...$tool->hasParameters() ? [
                        'parameters' => [
                            'type' => 'object',
                            'properties' => $tool->parametersAsArray(),
                            'required' => $tool->requiredParameters(),
                            // Strict mode requires additionalProperties: false on every object.
                            ...$strict ? ['additionalProperties' => false] : [],
                        ],
                    ] : [],
                ],
            ];
        }, $tools);
    }
}
