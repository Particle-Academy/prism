<?php

declare(strict_types=1);

namespace Tests\Providers\Anthropic;

use Prism\Prism\Providers\Anthropic\Enums\AnthropicCacheType;
use Prism\Prism\Providers\Anthropic\Maps\ToolMap;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;

it('maps tools', function (): void {
    $tool = (new Tool)
        ->as('search')
        ->for('Searching the web')
        ->withStringParameter('query', 'the detailed search query')
        ->using(fn (): string => '[Search results]');

    expect(ToolMap::map([$tool]))->toEqual([[
        'name' => 'search',
        'description' => 'Searching the web',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [
                'query' => (object) [
                    'description' => 'the detailed search query',
                    'type' => 'string',
                ],
            ],
            'required' => ['query'],
        ],
    ]]);
});

it('sets the cache typeif cacheType providerOptions is set on tool', function (mixed $cacheType): void {
    $tool = (new Tool)
        ->as('search')
        ->for('Searching the web')
        ->withStringParameter('query', 'the detailed search query')
        ->using(fn (): string => '[Search results]')
        ->withProviderOptions(['cacheType' => $cacheType, 'cacheTtl' => '1h']);

    expect(ToolMap::map([$tool]))->toEqual([[
        'name' => 'search',
        'description' => 'Searching the web',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [
                'query' => (object) [
                    'description' => 'the detailed search query',
                    'type' => 'string',
                ],
            ],
            'required' => ['query'],
        ],
        'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h'],
    ]]);
})->with([
    'ephemeral',
    AnthropicCacheType::Ephemeral->value,
]);

it('sets eager_input_streaming when eager_input_streaming provider option is true on tool', function (): void {
    $tool = (new Tool)
        ->as('search')
        ->for('Searching the web')
        ->withStringParameter('query', 'the detailed search query')
        ->using(fn (): string => '[Search results]')
        ->withProviderOptions(['eager_input_streaming' => true]);

    expect(ToolMap::map([$tool]))->toEqual([[
        'name' => 'search',
        'description' => 'Searching the web',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [
                'query' => (object) [
                    'description' => 'the detailed search query',
                    'type' => 'string',
                ],
            ],
            'required' => ['query'],
        ],
        'eager_input_streaming' => true,
    ]]);
});

it('omits eager_input_streaming when eager_input_streaming provider option is omitted or false', function (?bool $eagerInputStreaming): void {
    $tool = (new Tool)
        ->as('search')
        ->for('Searching the web')
        ->withStringParameter('query', 'the detailed search query')
        ->using(fn (): string => '[Search results]');

    if ($eagerInputStreaming !== null) {
        $tool = $tool->withProviderOptions(['eager_input_streaming' => $eagerInputStreaming]);
    }

    expect(ToolMap::map([$tool])[0])->not->toHaveKey('eager_input_streaming');
})->with([
    'omitted' => [null],
    'false' => [false],
]);

it('disallows additional properties on every object level in strict mode', function (): void {
    $tool = (new Tool)
        ->as('get_weather')
        ->for('Get the weather for a location')
        ->withObjectParameter('location', 'The location to look up', [
            new StringSchema('city', 'The city name'),
        ], ['city'])
        ->using(fn (): string => 'Sunny')
        ->withProviderOptions(['strict' => true]);

    // Compared as the JSON that is sent: a schema is an object there, whatever PHP type holds it.
    expect(json_decode((string) json_encode(ToolMap::map([$tool])), true))->toBe([[
        'name' => 'get_weather',
        'description' => 'Get the weather for a location',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'location' => [
                    'description' => 'The location to look up',
                    'type' => 'object',
                    'properties' => [
                        'city' => [
                            'description' => 'The city name',
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['city'],
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['location'],
            'additionalProperties' => false,
        ],
        'strict' => true,
    ]]);
});

it('disallows additional properties on a strict tool without parameters', function (): void {
    $tool = (new Tool)
        ->as('get_time')
        ->for('Get the current time')
        ->using(fn (): string => '12:00')
        ->withProviderOptions(['strict' => true]);

    expect(ToolMap::map([$tool])[0]['input_schema'])->toEqual([
        'type' => 'object',
        'properties' => new \stdClass,
        'required' => [],
        'additionalProperties' => false,
    ]);
});
