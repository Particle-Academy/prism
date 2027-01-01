<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEvent;

/*
 * An exception ends up in logs, so a moderation error tells why the text was
 * refused and by whom, and never repeats the text.
 */

function moderationAsk(string $provider, string $way, array|string $body): array
{
    config()->set("prism.providers.{$provider}.api_key", 'k');
    Http::fake(['*' => Http::response($body)])->preventStrayRequests();

    return match ($way) {
        'text' => [Prism::text()->using($provider, 'a/b')->withPrompt('go')->asText()],
        'structured' => [Prism::structured()->using($provider, 'a/b')->withPrompt('go')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured()],
        'stream' => iterator_to_array(Prism::text()->using($provider, 'a/b')->withPrompt('go')->asStream(), false),
    };
}

it('names the reason of a moderation error and not the text that was checked', function (string $provider, string $message, string $way): void {
    $error = ['code' => 403, 'message' => 'Flagged', 'metadata' => ['reasons' => ['violence', 'hate'], 'flagged_input' => 'SENT BY THE USER', 'provider_name' => 'Acme']];
    $shown = '';

    try {
        $events = moderationAsk($provider, $way, $way === 'stream' ? 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [], 'error' => $error])."\n\ndata: [DONE]\n\n" : ['error' => $error]);
        $shown = json_encode(array_map(fn (StreamEvent $event): array => $event->toArray(), $events));
    } catch (PrismException $e) {
        $shown = $e->getMessage();
        expect($shown)->toBe($message);
    }

    expect($shown)->toContain('Flagged')->not->toContain('SENT BY THE USER');
})->with([
    'openrouter' => ['openrouter', 'OpenRouter Moderation Error (Acme): Flagged. Reasons: violence, hate'],
    'requesty' => ['requesty', 'Requesty Moderation Error (Acme): Flagged. Reasons: violence, hate'],
])->with(['text', 'structured', 'stream']);
