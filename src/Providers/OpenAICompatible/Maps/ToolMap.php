<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Maps;

use Prism\Prism\Tool;

class ToolMap
{
    /**
     * @param  Tool[]  $tools
     * @return array<int, array<string, mixed>>
     */
    public static function map(array $tools): array
    {
        return array_values(array_map(fn (Tool $tool): array => [
            'type' => 'function',
            'function' => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => [
                    'type' => 'object',
                    'properties' => $tool->parametersAsArray() ?: (object) [],
                    'required' => $tool->requiredParameters(),
                ],
            ],
        ], $tools));
    }
}
