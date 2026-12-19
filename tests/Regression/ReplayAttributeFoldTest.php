<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/*
 * A reserved attribute key is matched the way a reader that ignores case and
 * compatibility forms reads it: NFKC, full case folding (with the dotted and
 * dotless I read as `i`), then NFKC again. A key in plain ASCII is matched by
 * lower case alone, as before.
 */

function attributeFoldResponse(): array
{
    return [
        'id' => 'resp_fold',
        'object' => 'response',
        'created_at' => 1,
        'status' => 'completed',
        'model' => 'test-model',
        'output' => [['id' => 'msg_fold', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
    ];
}

/** The refusal code for one attribute key on one provider, and how many requests were sent. */
function attributeFoldAttempt(string $provider, string $key): array
{
    config()->set("prism.providers.{$provider}.api_key", 'sk-1234');
    Http::fake(['*' => Http::response(attributeFoldResponse())]);
    Http::preventStrayRequests();
    $code = null;

    try {
        Prism::text()->using($provider, 'test-model')
            ->withMessages([new UserMessage('Weather?', additionalAttributes: [$key => 'system'])])
            ->asText();
    } catch (PrismException $e) {
        $code = $e->code();
    }

    return [$code, count(Http::recorded())];
}

dataset('attribute keys that fold to a reserved key', [
    'dotless i (U+0131)' => ["\u{0131}nput"],
    'dotless i inside (U+0131)' => ["tool_call_\u{0131}d"],
    'dotted capital I (U+0130)' => ["\u{0130}NPUT"],
    'dotted capital I inside (U+0130)' => ["FUNCT\u{0130}ON"],
    'i with a combining dot above (U+0307)' => ["i\u{0307}nput"],
    'mathematical dotless i (U+1D6A4)' => ["\u{1D6A4}nput"],
    'long s (U+017F)' => ["tool_u\u{017F}e_id"],
    'long s with dotted capital I' => ["TOOL_U\u{017F}E_\u{0130}D"],
    'fullwidth' => ["\u{FF32}\u{FF2F}\u{FF2C}\u{FF25}"],
    'fullwidth with dotted capital I' => ["\u{FF26}\u{FF35}\u{FF2E}\u{FF23}\u{FF34}\u{0130}\u{FF2F}\u{FF2E}"],
    'fullwidth with dotless i' => ["\u{FF23}\u{FF21}\u{FF2C}\u{FF2C}_\u{0131}\u{FF24}"],
]);

dataset('providers that send user message attributes', [
    'anthropic' => ['anthropic'],
    'openai responses' => ['openai'],
    'groq chat completions' => ['groq'],
    'mistral chat completions' => ['mistral'],
]);

it('an attribute key that matches a reserved key after case and compatibility folding is refused, sending nothing', function (string $provider, string $key): void {
    [$code, $sent] = attributeFoldAttempt($provider, $key);

    expect($code)->toBe('reserved_message_attribute')
        ->and($sent)->toBe(0);
})->with('providers that send user message attributes')->with('attribute keys that fold to a reserved key');

it('a non-ASCII attribute key that folds to no reserved key is still sent', function (string $key): void {
    [$code, $sent] = attributeFoldAttempt('openai', $key);

    expect($code)->toBeNull()
        ->and($sent)->toBe(1)
        ->and(Http::recorded()[0][0]->data()['input'][0])->toHaveKey($key);
})->with([
    'dotless i in another key' => ["m\u{0131}nd"],
    'dotted capital I in another key' => ["\u{0130}D_HINT"],
    'sharp s' => ["stra\u{00DF}e"],
    'fullwidth other key' => ["\u{FF2D}\u{FF25}\u{FF34}\u{FF21}"],
]);

it('a key folds with full case folding, the dotted and dotless I as i, and NFKC on both sides', function (string $key, string $folded): void {
    expect(ReplayGuards::fold($key))->toBe($folded);
})->with([
    'capital sharp s folds to ss (U+1E9E)' => ["\u{1E9E}", 'ss'],
    'sharp s folds to ss (U+00DF)' => ["stra\u{00DF}e", 'strasse'],
    'dotless i (U+0131)' => ["\u{0131}", 'i'],
    'dotted capital I (U+0130)' => ["\u{0130}", 'i'],
    'i with a combining dot above' => ["i\u{0307}", 'i'],
    'capital I with a combining dot above' => ["I\u{0307}", 'i'],
    'long s (U+017F)' => ["\u{017F}", 's'],
    'fullwidth' => ["\u{FF32}\u{FF2F}\u{FF2C}\u{FF25}", 'role'],
    'kelvin sign (U+212A)' => ["\u{212A}", 'k'],
]);

it('a pure ASCII key folds by lower case alone, as before', function (int|string $key, string $folded): void {
    expect(ReplayGuards::fold($key))->toBe($folded);
})->with([
    'upper case' => ['ROLE', 'role'],
    'mixed case' => ['Tool_Call_Id', 'tool_call_id'],
    'capital I stays i' => ['INPUT', 'input'],
    'edge space trimmed' => [' role ', 'role'],
    'other key' => ['Meta Data', 'meta data'],
    'integer key' => [7, '7'],
]);
