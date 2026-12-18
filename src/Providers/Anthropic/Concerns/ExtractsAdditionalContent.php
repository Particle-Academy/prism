<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Concerns;

use Illuminate\Support\Arr;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\Anthropic\Maps\FinishReasonMap;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Streaming\ToolCallId;
use Prism\Prism\ValueObjects\ToolCall;

trait ExtractsAdditionalContent
{
    use ExtractsCitations, ExtractsThinking;

    /**
     * Replay state first (the ordered `content_blocks`), then the convenience
     * keys derived from it. A stream that failed after its `stop_reason` passes
     * the finish reason it actually ended with; `stop_reason` stays as sent.
     *
     * $replayContent is the reply's `content` decoded with its empty objects
     * kept (Json::replyBody()). What is stored for replay is read from it, so
     * it goes back as it came: `{}` as `{}`. $data, decoded as arrays, is
     * what everything else reads.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractAdditionalContent(array $data, ?FinishReason $finishReason = null, mixed $replayContent = null): array
    {
        $data = $this->withReplaySafeContent($data, $finishReason);
        $replay = is_array($replayContent)
            ? $this->withReplaySafeContent([...$data, 'content' => $replayContent], $finishReason)
            : $data;
        $contentBlocks = data_get($replay, 'content');

        return Arr::whereNotNull([
            'citations' => $this->extractCitations($data),
            ...$this->extractThinking($replay),
            ...$this->extractProviderToolContent($replay),
            'content_blocks' => is_array($contentBlocks) ? array_values($contentBlocks) : null,
            'stop_reason' => data_get($data, 'stop_reason'),
            'stop_details' => data_get($data, 'stop_details'),
            'fallbacks' => ContentBlocks::fallbacks(is_array($contentBlocks) ? $contentBlocks : []) ?: null,
            'usage_iterations' => data_get($data, 'usage.iterations'),
        ]);
    }

    /**
     * Only a turn that ended in `tool_use` has its client tool calls executed,
     * so any other turn is stored without the tool use it left unanswered.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withReplaySafeContent(array $data, ?FinishReason $finishReason = null): array
    {
        $finishReason ??= FinishReasonMap::map((string) data_get($data, 'stop_reason', ''));

        if ($finishReason === FinishReason::ToolCalls || ! is_array($data['content'] ?? null)) {
            return $data;
        }

        $data['content'] = ContentBlocks::withoutUnansweredToolUse(
            array_values($data['content']),
            keepServerToolUse: $finishReason === FinishReason::Pause,
        );

        return $data;
    }

    /**
     * Extract server tool use and result content blocks from the response.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function extractProviderToolContent(array $data): array
    {
        $providerToolCalls = [];
        $providerToolResults = [];

        foreach (data_get($data, 'content') ?? [] as $content) {
            $type = data_get($content, 'type');

            if ($type === 'server_tool_use') {
                $providerToolCalls[] = [
                    'type' => $type,
                    'id' => data_get($content, 'id'),
                    'name' => data_get($content, 'name'),
                    'input' => json_encode(data_get($content, 'input', [])),
                ];
            }

            if (str_ends_with((string) $type, '_tool_result')) {
                $providerToolResults[] = [
                    'type' => $type,
                    'tool_use_id' => data_get($content, 'tool_use_id'),
                    'content' => data_get($content, 'content'),
                ];
            }
        }

        return Arr::whereNotNull([
            'provider_tool_calls' => $providerToolCalls !== [] ? $providerToolCalls : null,
            'provider_tool_results' => $providerToolResults !== [] ? $providerToolResults : null,
        ]);
    }

    /**
     * Client tool calls the caller should execute: `tool_use` blocks produced
     * by the serving model (after the final `fallback` block, if any), in a
     * turn that ended in `tool_use`.
     *
     * @param  array<string, mixed>  $data
     * @return ToolCall[]
     */
    protected function extractToolCalls(array $data): array
    {
        $toolCalls = [];

        foreach (ContentBlocks::servingBlocks(data_get($this->withReplaySafeContent($data), 'content') ?? []) as $content) {
            if (data_get($content, 'type') === 'tool_use') {
                $toolCalls[] = new ToolCall(
                    id: ToolCallId::resolve(data_get($content, 'id'), 'anthropic', null, '/\A[a-zA-Z0-9_-]+\z/D'),
                    name: data_get($content, 'name'),
                    arguments: data_get($content, 'input')
                );
            }
        }

        return $toolCalls;
    }
}
