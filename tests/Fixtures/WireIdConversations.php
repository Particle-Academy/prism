<?php

declare(strict_types=1);

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A thread with no repeated tool-call id, replaying stored provider content
 * where the provider has it: Anthropic content blocks (a signed thinking
 * block, a call whose input is an empty object, a server tool call and its
 * result), OpenAI Responses output items. Its body must go out exactly as it
 * did before tool-call wire ids existed.
 *
 * @return list<mixed>
 */
function wireIdNoDuplicateConversation(string $label): array
{
    $results = fn (array $results): ToolResultMessage => str_ends_with($label, '-cached')
        ? (new ToolResultMessage($results))->withProviderOptions(['cacheType' => 'ephemeral'])
        : new ToolResultMessage($results);

    $first = match ($label) {
        'anthropic' => new AssistantMessage('', [new ToolCall('toolu_a', 'probe', []), new ToolCall('toolu_b', 'probe', ['q' => 'b'])], ['content_blocks' => [
            ['type' => 'thinking', 'thinking' => 'Think.', 'signature' => 'sig-1'],
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
            ['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'probe', 'input' => new stdClass],
            ['type' => 'tool_use', 'id' => 'toolu_b', 'name' => 'probe', 'input' => ['q' => 'b']],
        ]]),
        'openai' => new AssistantMessage('', [new ToolCall('fc_a', 'probe', [], 'call_a'), new ToolCall('fc_b', 'probe', ['q' => 'b'], 'call_b')], ['output_items' => [
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
            ['type' => 'function_call', 'id' => 'fc_a', 'call_id' => 'call_a', 'name' => 'probe', 'arguments' => '{}', 'status' => 'completed'],
            ['type' => 'function_call', 'id' => 'fc_b', 'call_id' => 'call_b', 'name' => 'probe', 'arguments' => '{"q":"b"}', 'status' => 'completed'],
        ]]),
        default => new AssistantMessage('Calling.', [new ToolCall('call_a', 'probe', []), new ToolCall('call_b', 'probe', ['q' => 'b'])]),
    };
    [$a, $b, $c] = match ($label) {
        'anthropic' => ['toolu_a', 'toolu_b', 'toolu_c'],
        'openai' => ['fc_a', 'fc_b', 'fc_c'],
        default => ['call_a', 'call_b', 'call_c'],
    };

    return [
        new UserMessage('go'),
        $first,
        $results([new ToolResult($a, 'probe', [], 'ok a', 'call_a'), new ToolResult($b, 'probe', ['q' => 'b'], 'ok b', 'call_b')]),
        new AssistantMessage('', [new ToolCall($c, 'probe', ['q' => 'c'], 'call_c')]),
        $results([new ToolResult($c, 'probe', ['q' => 'c'], 'ok c', 'call_c')]),
    ];
}

/** The providers whose bodies are pinned before and after. */
function wireIdGoldenLabels(): array
{
    return ['anthropic', 'openai', 'openai-chat', 'mistral', 'xai', 'groq', 'openrouter', 'openrouter-cached', 'qwen', 'requesty-cached', 'deepseek', 'azure', 'z'];
}
