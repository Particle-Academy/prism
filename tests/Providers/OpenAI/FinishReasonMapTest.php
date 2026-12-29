<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\OpenAI\Maps\FinishReasonMap;

it('maps incomplete status to Length', function (): void {
    expect(FinishReasonMap::map('incomplete'))->toBe(FinishReason::Length);
});

it('maps length status to Length', function (): void {
    expect(FinishReasonMap::map('length'))->toBe(FinishReason::Length);
});

it('maps failed status to Error', function (): void {
    expect(FinishReasonMap::map('failed'))->toBe(FinishReason::Error);
});

it('maps completed status with message type to Stop', function (): void {
    expect(FinishReasonMap::map('completed', 'message'))->toBe(FinishReason::Stop);
});

it('maps completed status with function_call type to ToolCalls', function (): void {
    expect(FinishReasonMap::map('completed', 'function_call'))->toBe(FinishReason::ToolCalls);
});

it('maps completed status with the type of a tool that OpenAI runs to Stop', function (string $type): void {
    expect(FinishReasonMap::map('completed', $type))->toBe(FinishReason::Stop);
})->with([
    'web_search_call',
    'file_search_call',
    'code_interpreter_call',
    'image_generation_call',
    'mcp_call',
]);

it('maps completed status with any other _call type to ToolCalls', function (string $type): void {
    expect(FinishReasonMap::map('completed', $type))->toBe(FinishReason::ToolCalls);
})->with([
    'computer_call',
    'local_shell_call',
    'shell_call',
    'apply_patch_call',
    'custom_tool_call',
    'tool_search_call',
    'some_new_call',
]);

it('maps completed status with reasoning type to Unknown', function (): void {
    expect(FinishReasonMap::map('completed', 'reasoning'))->toBe(FinishReason::Unknown);
});

it('maps completed status with unknown type to Unknown', function (): void {
    expect(FinishReasonMap::map('completed', 'other'))->toBe(FinishReason::Unknown);
});

it('maps empty status to Unknown', function (): void {
    expect(FinishReasonMap::map(''))->toBe(FinishReason::Unknown);
});

it('maps unrecognized status to Unknown', function (): void {
    expect(FinishReasonMap::map('some_new_status'))->toBe(FinishReason::Unknown);
});
