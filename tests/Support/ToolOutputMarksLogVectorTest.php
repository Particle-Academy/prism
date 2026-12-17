<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Log;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\ToolResult;

/*
|--------------------------------------------------------------------------
| The tool_output log line: the cross-language vector
|--------------------------------------------------------------------------
|
| The TypeScript and Python ports copy these vectors byte for byte. The type
| and id are JSON-encoded with slashes and Unicode left as they are, U+2028
| and U+2029 escaped, and invalid UTF-8 replaced with U+FFFD.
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
Prism: dropped 3 tool_output cache breakpoint(s) from "tool_result" "call_\"x\"/\n\u2028é\\�" (tool output is data and never places a breakpoint).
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
