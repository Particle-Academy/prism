<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

it('returns a copy with the options and leaves the original alone', function (object $original): void {
    $original->withProviderOptions(['cacheType' => 'ephemeral', 'cacheTtl' => '5m']);

    $copy = $original->copyWithProviderOptions(['cacheTtl' => '1h', 'other' => true]);

    expect($copy)->toBeInstanceOf($original::class)
        ->and($copy->providerOptions())->toBe(['cacheType' => 'ephemeral', 'cacheTtl' => '1h', 'other' => true])
        ->and($original->providerOptions())->toBe(['cacheType' => 'ephemeral', 'cacheTtl' => '5m']);
})->with([
    'user message' => fn (): UserMessage => new UserMessage('Hi'),
    'assistant message' => fn (): AssistantMessage => new AssistantMessage('Hi'),
    'system message' => fn (): SystemMessage => new SystemMessage('Hi'),
    'tool result message' => fn (): ToolResultMessage => new ToolResultMessage([]),
    'media' => fn (): Image => Image::fromUrl('https://example.com/a.png'),
    'tool' => fn () => Tool::as('search')->for('Search')->using(fn (): string => 'found'),
]);

it('marks only the newest message of a conversation that is kept', function (): void {
    $history = [];

    foreach (range(1, 5) as $step) {
        $latest = new UserMessage("Step {$step}");
        $sent = MessageMap::map([...$history, $latest->copyWithProviderOptions(['cacheType' => 'ephemeral'])]);
        $history[] = $latest;

        $marked = array_keys(array_filter($sent, fn (array $message): bool => isset($message['content'][0]['cache_control'])));

        expect($marked)->toBe([$step - 1]);
    }
});

it('runs the handler of a copied tool', function (): void {
    $tool = Tool::as('search')->for('Search')->withStringParameter('query', 'The query')
        ->using(fn (string $query): string => "found {$query}");

    $copy = $tool->copyWithProviderOptions(['cacheType' => 'ephemeral']);

    expect($copy->name())->toBe('search')
        ->and($copy->handle(query: 'prism'))->toBe('found prism');
});
