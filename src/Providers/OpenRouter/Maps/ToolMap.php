<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenRouter\Maps;

use Prism\Prism\Tool;

class ToolMap
{
    /**
     * @param  array<int, Tool>  $tools
     * @return array<int, mixed>
     */
    public static function map(array $tools): array
    {
        return array_map(function (Tool $tool): array {
            $strict = (bool) $tool->providerOptions('strict');
            $properties = $tool->hasParameters() ? $tool->parametersAsArray() : [];

            return [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    ...$strict ? ['strict' => true] : [],
                    ...$tool->hasParameters() ? [
                        'parameters' => [
                            'type' => 'object',
                            'properties' => $properties === [] ? new \stdClass : $properties,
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
