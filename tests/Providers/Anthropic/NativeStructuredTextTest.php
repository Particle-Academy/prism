<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Response;

/*
 * Native structured output is read from the last text block. When that one
 * holds no JSON, the text blocks are read together, as one answer can be
 * written in several blocks with thinking between them.
 */

/** @param  list<string|null>  $blocks  a text, or null for a thinking block */
function nativeStructured(array $blocks, string $stopReason = 'end_turn'): Response
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::fake(['*' => Http::response([
        'id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'm',
        'content' => array_map(fn (?string $text): array => $text === null
            ? ['type' => 'thinking', 'thinking' => 'Hm.', 'signature' => 's']
            : ['type' => 'text', 'text' => $text], $blocks),
        'stop_reason' => $stopReason,
        'usage' => ['input_tokens' => 12, 'output_tokens' => 7],
    ])])->preventStrayRequests();

    return Prism::structured()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('go')
        ->withProviderOptions(['use_tool_calling' => false])
        ->withSchema(new ObjectSchema('o', 'o', [new StringSchema('result', 'r')], ['result']))
        ->asStructured();
}

it('reads the document of the text blocks', function (array $blocks, array $expected): void {
    $response = nativeStructured($blocks);

    expect($response->structured)->toBe($expected);
    Http::assertSentCount(1);
})->with([
    'one block' => [['{"result":"hello"}'], ['result' => 'hello']],
    'split around thinking' => [['{"result":', null, '"hello"}'], ['result' => 'hello']],
    'split in the middle of a word' => [['{"result":"hel', null, 'lo"}'], ['result' => 'hello']],
    'an empty block at the end' => [['{"result":"hello"}', null, ''], ['result' => 'hello']],
    'words and then the document' => [['Let me look. ', null, '{"result":"hello"}'], ['result' => 'hello']],
    'an example and then the document' => [['{"result":"first"}', null, '{"result":"last"}'], ['result' => 'last']],
    'an empty object after words' => [['Nothing found. ', '{}'], []],
    'an empty list after words' => [['Nothing found. ', '[]'], []],
    'an empty object after an empty one' => [['{}', null, '{}'], []],
    'an empty object and then the document' => [['{}', null, '{"result":"hello"}'], ['result' => 'hello']],
]);

it('shows the text when no document is in it', function (array $blocks, string $text): void {
    expect(fn (): Response => nativeStructured($blocks))
        ->toThrow(PrismStructuredDecodingException::class, 'Structured object could not be decoded. Received: '.$text);
})->with([
    'one block' => [['I cannot do that.'], 'I cannot do that.'],
    'two blocks' => [['I cannot ', null, 'do that.'], 'I cannot do that.'],
    'JSON that is no document' => [['null'], 'null'],
    'a number' => [['5'], '5'],
    'no text' => [[null], ''],
    'the document and then words' => [['{"result":"hello"}', ' Done.'], '{"result":"hello"} Done.'],
    'the document and then an empty object' => [['{"result":"hello"}', null, '{}'], '{"result":"hello"}{}'],
    'the document and then an empty list' => [['{"result":"hello"}', '[]'], '{"result":"hello"}[]'],
    'the document in pieces and then an empty object' => [['{"result":', null, '"hello"}', '{}'], '{"result":"hello"}{}'],
    'the document, words and then an empty object' => [['{"result":"hello"}', ' Or: ', '{}'], '{"result":"hello"} Or: {}'],
]);

it('keeps a reply that was cut off without an error', function (): void {
    $response = nativeStructured(['{"result":"hel'], 'max_tokens');

    expect($response->structured)->toBe([])
        ->and($response->text)->toBe('');
});
