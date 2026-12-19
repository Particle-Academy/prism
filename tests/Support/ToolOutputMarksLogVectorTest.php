<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| The tool_output log line: the cross-language vector
|--------------------------------------------------------------------------
|
| The TypeScript and Python ports copy these vectors byte for byte. The type
| and id are written as JSON strings: `"` and `\` escaped, every codepoint in
| ToolOutputMarks::LOG_ESCAPED written as a lowercase \uXXXX (C0, DEL, C1,
| U+061C, U+200E/F, U+2028/9, U+202A-202E, U+2066-2069, U+FEFF), slashes and
| other Unicode left as they are, and invalid UTF-8 replaced with U+FFFD.
|
*/

it('writes the tool_output line exactly, for each vector', function (string $type, string $id, int $removed, string $expected): void {
    Log::spy();

    ToolOutputMarks::report($type, $id, $removed);

    Log::shouldHaveReceived('warning')->once()->with($expected);
})->with([
    'plain tool result' => ['tool_result', 'call_1', 2, <<<'LINE'
Prism: dropped 2 tool_output cache breakpoint(s) from "tool_result" "call_1" (tool output is data and never places a breakpoint).
LINE],
    'replayed server tool result' => ['web_search_tool_result', 'srvtoolu_01A', 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "web_search_tool_result" "srvtoolu_01A" (tool output is data and never places a breakpoint).
LINE],
    'odd id' => ['tool_result', 'call_'.chr(34).'x'.chr(34).'/'.chr(10)."\u{2028}\u{e9}".chr(92).chr(255), 3, <<<'LINE'
Prism: dropped 3 tool_output cache breakpoint(s) from "tool_result" "call_\"x\"/\u000a\u2028é\\�" (tool output is data and never places a breakpoint).
LINE],
    'line breaks and tab' => ['tool_result', 'x'.chr(10).'y'.chr(13).chr(10).'z'.chr(9).'w', 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "x\u000ay\u000d\u000az\u0009w" (tool output is data and never places a breakpoint).
LINE],
    'NUL, C0 and DEL' => ['tool_result', chr(0).chr(1).chr(31).chr(8).chr(12).chr(127), 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "\u0000\u0001\u001f\u0008\u000c\u007f" (tool output is data and never places a breakpoint).
LINE],
    'C1 controls, NEL and CSI' => ['tool_result', "a\u{80}\u{85}MARKED\u{9b}31m\u{9f}", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "a\u0080\u0085MARKED\u009b31m\u009f" (tool output is data and never places a breakpoint).
LINE],
    'line and paragraph separators' => ['tool_result', "p\u{2028}q\u{2029}r", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "p\u2028q\u2029r" (tool output is data and never places a breakpoint).
LINE],
    'bidi marks and embeddings' => ['tool_result', "\u{200e}\u{200f}\u{202a}\u{202b}\u{202c}\u{202d}\u{202e}x", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "\u200e\u200f\u202a\u202b\u202c\u202d\u202ex" (tool output is data and never places a breakpoint).
LINE],
    'bidi isolates and the Arabic letter mark' => ['tool_result', "\u{2066}\u{2067}\u{2068}\u{2069}\u{61c}y", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "\u2066\u2067\u2068\u2069\u061cy" (tool output is data and never places a breakpoint).
LINE],
    'byte order mark' => ['tool_result', "\u{feff}call", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "\ufeffcall" (tool output is data and never places a breakpoint).
LINE],
    'neighbours left as they are' => ['tool_result', "\u{7e}\u{a0}\u{200d}\u{202f}\u{206a}\u{fffe}\u{e9}", 1, <<<'LINE'
Prism: dropped 1 tool_output cache breakpoint(s) from "tool_result" "~ ‍ ⁪￾é" (tool output is data and never places a breakpoint).
LINE],
]);

it('writes nothing when no mark was removed', function (): void {
    Log::spy();

    ToolOutputMarks::report('tool_result', 'call_1', 0);

    Log::shouldNotHaveReceived('warning');
});

it('names the tool call and counts every mark at any depth, once per tool result', function (): void {
    Log::spy();
    $toolResult = new ToolResult('call_7', 'search', [], [
        ['type' => 'text', 'text' => 'a', 'cache_control' => ['type' => 'ephemeral']],
        ['meta' => ['deeper' => ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]]],
    ]);

    ToolOutputMarks::fromResult($toolResult);
    ToolOutputMarks::forWire($toolResult);

    Log::shouldHaveReceived('warning')->once()->with('Prism: dropped 2 tool_output cache breakpoint(s) from "tool_result" "call_7" (tool output is data and never places a breakpoint).');
});

it('writes every line of the cross-language fixture byte for byte', function (): void {
    // The type and id strings are the ports' form, where an invalid byte is a
    // lone surrogate PHP's decoder refuses; PHP reads only the *_hex bytes.
    $json = (string) preg_replace('/(?<!\x5Cud[89ab][0-9a-f]{2})\x5Cud[c-f][0-9a-f]{2}/i', '?', (string) file_get_contents(__DIR__.'/../Fixtures/tool-output-report-lines.json'));
    $fixture = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $lines = [];
    Log::listen(function (MessageLogged $logged) use (&$lines): void {
        $lines[] = $logged->message;
    });

    expect($fixture['vectors'])->toHaveCount(31);

    foreach ($fixture['vectors'] as $vector) {
        $lines = [];
        ToolOutputMarks::report((string) hex2bin((string) $vector['type_hex']), (string) hex2bin((string) $vector['id_hex']), $vector['count']);

        expect($lines)->toBe($vector['line_hex'] === null ? [] : [(string) hex2bin((string) $vector['line_hex'])], $vector['name']);
    }
});
