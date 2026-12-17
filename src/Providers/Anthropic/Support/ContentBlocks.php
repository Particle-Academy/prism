<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Support;

use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\ToolCall;
use stdClass;

/**
 * Helpers for the ordered `content` array of an Anthropic message, which Prism
 * stores verbatim as `additionalContent['content_blocks']` and replays as-is.
 */
class ContentBlocks
{
    public const THINKING_TYPES = ['thinking', 'redacted_thinking'];

    /**
     * Block types that never carry `cache_control` on replay.
     */
    public const UNCACHEABLE_TYPES = ['thinking', 'redacted_thinking', 'fallback', 'connector_text'];

    /**
     * Block types dropped from the replayed turn when they precede the final
     * `fallback` block (server-side fallback echo rules).
     */
    public const DROPPED_BEFORE_FALLBACK = ['thinking', 'redacted_thinking', 'connector_text', 'tool_use'];

    /**
     * Server-executed tool use, answered by a `*_tool_result` block in the same turn.
     */
    public const SERVER_TOOL_USE_TYPES = ['server_tool_use', 'mcp_tool_use'];

    /** How deep tool output may nest; deeper (or cyclic) output is refused. */
    public const MAX_TOOL_OUTPUT_DEPTH = 512;

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     */
    public static function lastFallbackIndex(array $blocks): ?int
    {
        $lastIndex = null;

        foreach (array_values($blocks) as $index => $block) {
            if (($block['type'] ?? null) === 'fallback') {
                $lastIndex = $index;
            }
        }

        return $lastIndex;
    }

    /**
     * Blocks produced by the model that served the response: everything after
     * the final `fallback` block, or every block when there is none.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function servingBlocks(array $blocks): array
    {
        $blocks = array_values($blocks);
        $lastFallback = self::lastFallbackIndex($blocks);

        return $lastFallback === null ? $blocks : array_slice($blocks, $lastFallback + 1);
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function thinkingBlocks(array $blocks): array
    {
        return array_values(array_filter(
            $blocks,
            fn (array $block): bool => in_array($block['type'] ?? null, self::THINKING_TYPES, true)
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array{from: mixed, to: mixed}>
     */
    public static function fallbacks(array $blocks): array
    {
        $fallbacks = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'fallback') {
                $fallbacks[] = [
                    'from' => data_get($block, 'from.model'),
                    'to' => data_get($block, 'to.model'),
                ];
            }
        }

        return $fallbacks;
    }

    /**
     * Applies the server-side fallback echo projection without reordering:
     * `fallback` blocks, text and everything after the final `fallback` block
     * are kept; thinking, redacted thinking, connector text, client tool use
     * and unpaired server tool use before it are dropped.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function forReplay(array $blocks): array
    {
        $blocks = array_values($blocks);
        $lastFallback = self::lastFallbackIndex($blocks);
        $resultIds = self::serverToolResultIds($blocks);

        $replayed = [];

        foreach ($blocks as $index => $block) {
            if ($lastFallback !== null && $index < $lastFallback && self::isDroppedBeforeFallback($block, $resultIds)) {
                continue;
            }

            $replayed[] = self::normalizeForReplay($block);
        }

        return $replayed;
    }

    /**
     * Replay-safe content for a turn that did not end in `tool_use`. Its client
     * tool calls are never executed, so `tool_use` blocks are dropped (they
     * would replay without a `tool_result`), and so is server tool use without
     * its result, unless the turn paused to let the server tool continue.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function withoutUnansweredToolUse(array $blocks, bool $keepServerToolUse = false): array
    {
        $resultIds = self::serverToolResultIds($blocks);

        return array_values(array_filter(
            $blocks,
            fn (array $block): bool => ! self::isUnansweredToolUse($block, $resultIds, $keepServerToolUse)
        ));
    }

    /**
     * $value as JSON would send it, with every `cache_control` key removed at
     * any depth, and the number removed added to $removed.
     *
     * Objects are read the way json_encode reads them (JsonSerializable first,
     * otherwise public properties) and rebuilt as plain objects, so a mark
     * inside one is found too and `{}` stays `{}`. The result is rebuilt by
     * value: nothing the caller holds is changed, even through a PHP
     * reference. The walk is iterative and stops at MAX_TOOL_OUTPUT_DEPTH,
     * which also ends any cycle, with a refusal before anything is sent.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function withoutMarks(mixed $value, int &$removed): mixed
    {
        [$kind, $payload] = self::jsonNode($value);

        if ($kind === 'scalar') {
            return $payload;
        }

        // The frame being built is a local; $parents holds the frames above it.
        // Every level is a fresh copy, so nothing the caller holds is written.
        /** @var array{kind: string, items: array<array-key, mixed>, keys: list<array-key>, next: int, out: array<array-key, mixed>, key: array-key|null} $frame */
        $frame = ['kind' => $kind, 'items' => $payload, 'keys' => array_keys($payload), 'next' => 0, 'out' => [], 'key' => null];
        /** @var list<array{kind: string, items: array<array-key, mixed>, keys: list<array-key>, next: int, out: array<array-key, mixed>, key: array-key|null}> $parents */
        $parents = [];

        while (true) {
            if ($frame['next'] < count($frame['keys'])) {
                $key = $frame['keys'][$frame['next']];
                $frame['next']++;

                if ($key === 'cache_control') {
                    $removed++;

                    continue;
                }

                [$childKind, $childPayload] = self::jsonNode($frame['items'][$key]);

                if ($childKind === 'scalar') {
                    $frame['out'][$key] = $childPayload;

                    continue;
                }

                if (count($parents) + 1 >= self::MAX_TOOL_OUTPUT_DEPTH) {
                    throw PrismException::coded('invalid_tool_output', sprintf(
                        'Anthropic: tool output nests deeper than %d levels, or refers to itself, so it cannot be sent.',
                        self::MAX_TOOL_OUTPUT_DEPTH,
                    ));
                }

                $parents[] = $frame;
                $frame = ['kind' => $childKind, 'items' => $childPayload, 'keys' => array_keys($childPayload), 'next' => 0, 'out' => [], 'key' => $key];

                continue;
            }

            $built = $frame['kind'] === 'object' ? (object) $frame['out'] : $frame['out'];
            $parent = array_pop($parents);

            if ($parent === null) {
                return $built;
            }

            $parent['out'][$frame['key']] = $built;
            $frame = $parent;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<string, mixed>  $cacheControl
     * @return array<int, array<string, mixed>>
     */
    public static function withCacheControl(array $blocks, array $cacheControl): array
    {
        for ($index = count($blocks) - 1; $index >= 0; $index--) {
            if (! in_array($blocks[$index]['type'] ?? null, self::UNCACHEABLE_TYPES, true)) {
                $blocks[$index]['cache_control'] = $cacheControl;

                break;
            }
        }

        return $blocks;
    }

    /**
     * The JSON type of $value and the data JSON would send for it.
     *
     * @return array{0: 'array'|'object', 1: array<array-key, mixed>}|array{0: 'scalar', 1: mixed}
     */
    protected static function jsonNode(mixed $value): array
    {
        for ($unwrap = 0; $value instanceof JsonSerializable; $unwrap++) {
            if ($unwrap === self::MAX_TOOL_OUTPUT_DEPTH) {
                throw PrismException::coded('invalid_tool_output', 'Anthropic: tool output serialises to itself, so it cannot be sent.');
            }

            $value = $value->jsonSerialize();
        }

        if (is_array($value)) {
            return ['array', $value];
        }

        if (is_object($value)) {
            return ['object', get_object_vars($value)];
        }

        return ['scalar', $value];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<int, string>  $serverToolResultIds
     */
    protected static function isDroppedBeforeFallback(array $block, array $serverToolResultIds): bool
    {
        $type = $block['type'] ?? null;

        if (in_array($type, self::DROPPED_BEFORE_FALLBACK, true)) {
            return true;
        }

        return $type === 'server_tool_use'
            && ! in_array($block['id'] ?? null, $serverToolResultIds, true);
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<int, string>  $serverToolResultIds
     */
    protected static function isUnansweredToolUse(array $block, array $serverToolResultIds, bool $keepServerToolUse): bool
    {
        $type = $block['type'] ?? null;

        if ($type === 'tool_use') {
            return true;
        }

        return ! $keepServerToolUse
            && in_array($type, self::SERVER_TOOL_USE_TYPES, true)
            && ! in_array($block['id'] ?? null, $serverToolResultIds, true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, string>
     */
    protected static function serverToolResultIds(array $blocks): array
    {
        $ids = [];

        foreach ($blocks as $block) {
            if (str_ends_with((string) ($block['type'] ?? ''), '_tool_result') && isset($block['tool_use_id'])) {
                $ids[] = $block['tool_use_id'];
            }
        }

        return $ids;
    }

    /**
     * JSON objects decode to PHP arrays, so an empty tool input would be
     * re-encoded as `[]`. Restore it as an object. The API requires an object
     * here, so tool input a request cannot carry replays empty, as it does on
     * the streaming path; the tool result beside it reports the error.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    protected static function normalizeForReplay(array $block): array
    {
        if (! array_key_exists('input', $block)) {
            return $block;
        }

        if (self::isToolUse($block) && (new ToolCall('', '', $block['input']))->hasMalformedArguments()) {
            $block['input'] = [];
        }

        if ($block['input'] === []) {
            $block['input'] = new stdClass;
        }

        return $block;
    }

    /**
     * @param  array<string, mixed>  $block
     */
    protected static function isToolUse(array $block): bool
    {
        return in_array($block['type'] ?? null, ['tool_use', ...self::SERVER_TOOL_USE_TYPES], true);
    }
}
