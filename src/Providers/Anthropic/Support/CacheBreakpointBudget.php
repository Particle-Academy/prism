<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Support;

use Illuminate\Support\Facades\Log;
use Prism\Prism\Exceptions\PrismException;

/**
 * Keeps a request inside Anthropic's cache-breakpoint rules, across every
 * source of a mark at once.
 *
 * Marks reach a request from many places: tools, system prompts, messages,
 * media, the tool-result option, stability hints and the top-level automatic
 * option. Each source is reasonable on its own, and together they can exceed
 * the limit of four or put a one-hour entry after a five-minute one -- both
 * answered with a 400, after the caller has paid for nothing.
 *
 * So the FINAL payload is checked once, here, and only marks Prism placed on
 * the caller's behalf are given up: the automatic top-level mark first, then
 * marks derived from stability hints, latest first. A mark the caller wrote
 * explicitly is never dropped quietly; if explicit marks alone break a rule,
 * the request is refused before it is sent.
 *
 * Only STRUCTURAL positions are read: `tools[i]`, `system[i]`,
 * `messages[i].content[j]` and the blocks of a tool result's content array. A
 * `cache_control` key inside tool-call input or any other data is data, and is
 * neither counted nor touched.
 */
class CacheBreakpointBudget
{
    public const MAX_BREAKPOINTS = 4;

    public const KIND_AUTOMATIC = 'automatic';

    public const KIND_DERIVED = 'derived';

    public const KIND_EXPLICIT = 'explicit';

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $derivedPaths  dotted paths of marks Prism derived from hints
     * @return array<string, mixed>
     */
    public static function enforce(array $payload, array $derivedPaths = []): array
    {
        while (true) {
            $marks = static::marks($payload, $derivedPaths);
            $victim = static::nextVictim($payload, $marks);

            if ($victim === null) {
                return $payload;
            }

            [$mark, $rule] = $victim;

            Log::warning(sprintf(
                'Prism: dropped the %s cache breakpoint at %s (%s).',
                $mark['kind'],
                $mark['path'],
                $rule,
            ));

            $payload = static::without($payload, $mark['path']);
        }
    }

    /**
     * Every mark in render order, the automatic one last.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $derivedPaths
     * @return list<array{path: string, kind: string, rank: int|null, ttl: string|null}>
     */
    public static function marks(array $payload, array $derivedPaths = []): array
    {
        $found = [];

        foreach (['tools', 'system'] as $section) {
            if (! is_array($payload[$section] ?? null)) {
                continue;
            }

            foreach ($payload[$section] as $index => $block) {
                if (is_array($block) && is_array($block['cache_control'] ?? null)) {
                    $found["{$section}.{$index}"] = $block['cache_control'];
                }
            }
        }

        if (is_array($payload['messages'] ?? null)) {
            foreach ($payload['messages'] as $m => $message) {
                if (! is_array($message)) {
                    continue;
                }
                if (! is_array($message['content'] ?? null)) {
                    continue;
                }
                foreach ($message['content'] as $b => $block) {
                    if (! is_array($block)) {
                        continue;
                    }

                    if (is_array($block['cache_control'] ?? null)) {
                        $found["messages.{$m}.content.{$b}"] = $block['cache_control'];
                    }

                    if (($block['type'] ?? null) === 'tool_result' && is_array($block['content'] ?? null)) {
                        foreach ($block['content'] as $n => $nested) {
                            if (is_array($nested) && is_array($nested['cache_control'] ?? null)) {
                                $found["messages.{$m}.content.{$b}.content.{$n}"] = $nested['cache_control'];
                            }
                        }
                    }
                }
            }
        }

        $marks = [];

        foreach ($found as $path => $control) {
            $marks[] = [
                'path' => $path,
                'kind' => in_array($path, $derivedPaths, true) ? self::KIND_DERIVED : self::KIND_EXPLICIT,
                'rank' => static::rank($control),
                'ttl' => static::ttl($control),
            ];
        }

        if (is_array($payload['cache_control'] ?? null)) {
            $marks[] = [
                'path' => 'cache_control',
                'kind' => self::KIND_AUTOMATIC,
                'rank' => static::rank($payload['cache_control']),
                'ttl' => static::ttl($payload['cache_control']),
            ];
        }

        return $marks;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{path: string, kind: string, rank: int|null, ttl: string|null}>  $marks
     * @return array{0: array{path: string, kind: string, rank: int|null, ttl: string|null}, 1: string}|null
     */
    protected static function nextVictim(array $payload, array $marks): ?array
    {
        $automatic = null;

        foreach ($marks as $mark) {
            if ($mark['kind'] === self::KIND_AUTOMATIC) {
                $automatic = $mark;
            }
        }

        // 1. An explicit TTL on the last block that differs from the
        //    automatic one is a 400; the automatic mark gives way.
        if ($automatic !== null) {
            $last = static::lastBlockPath($payload);

            foreach ($marks as $mark) {
                if ($mark['path'] === $last && $mark['ttl'] !== $automatic['ttl']) {
                    return [$automatic, 'its TTL differs from the mark on the last block'];
                }
            }
        }

        // 2. A longer TTL may not follow a shorter one.
        $count = count($marks);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($marks[$i]['rank'] !== 1) {
                    continue;
                }
                if ($marks[$j]['rank'] !== 2) {
                    continue;
                }
                if (static::droppable($marks[$j])) {
                    return [$marks[$j], "a 1h breakpoint may not follow the 5m one at {$marks[$i]['path']}"];
                }

                if (static::droppable($marks[$i])) {
                    return [$marks[$i], "it is 5m and precedes the 1h breakpoint at {$marks[$j]['path']}"];
                }

                throw PrismException::coded('cache_breakpoint_conflict', sprintf(
                    'Anthropic requires longer cache TTLs before shorter ones, but the 1h breakpoint at %s follows the 5m breakpoint at %s. Both were set explicitly.',
                    $marks[$j]['path'],
                    $marks[$i]['path'],
                ));
            }
        }

        // 3. At most four.
        if ($count > self::MAX_BREAKPOINTS) {
            if ($automatic !== null) {
                return [$automatic, 'more than '.self::MAX_BREAKPOINTS.' breakpoints'];
            }

            foreach (array_reverse($marks) as $mark) {
                if ($mark['kind'] === self::KIND_DERIVED) {
                    return [$mark, 'more than '.self::MAX_BREAKPOINTS.' breakpoints'];
                }
            }

            throw PrismException::coded('cache_breakpoint_conflict', sprintf(
                'Anthropic allows at most %d cache breakpoints per request, and %d were set explicitly.',
                self::MAX_BREAKPOINTS,
                $count,
            ));
        }

        return null;
    }

    /**
     * @param  array{path: string, kind: string, rank: int|null, ttl: string|null}  $mark
     */
    protected static function droppable(array $mark): bool
    {
        return $mark['kind'] !== self::KIND_EXPLICIT;
    }

    /**
     * The path of the last block automatic caching would land on.
     *
     * @param  array<string, mixed>  $payload
     */
    protected static function lastBlockPath(array $payload): ?string
    {
        $messages = $payload['messages'] ?? null;

        if (! is_array($messages) || $messages === []) {
            return null;
        }

        $m = array_key_last($messages);
        $content = $messages[$m]['content'] ?? null;

        if (! is_array($content)) {
            return null;
        }

        for ($b = count($content) - 1; $b >= 0; $b--) {
            if (is_array($content[$b] ?? null) && ! in_array($content[$b]['type'] ?? null, ContentBlocks::UNCACHEABLE_TYPES, true)) {
                return "messages.{$m}.content.{$b}";
            }
        }

        return null;
    }

    /**
     * 1 for a five-minute mark, 2 for an hour, null for a TTL this does not judge.
     *
     * @param  array<mixed>  $control
     */
    protected static function rank(array $control): ?int
    {
        return match (static::ttl($control)) {
            '5m' => 1,
            '1h' => 2,
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $control
     */
    protected static function ttl(array $control): ?string
    {
        $ttl = $control['ttl'] ?? '5m';

        return is_string($ttl) ? $ttl : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function without(array $payload, string $path): array
    {
        if ($path === 'cache_control') {
            unset($payload['cache_control']);

            return $payload;
        }

        $segments = explode('.', $path);
        $node = &$payload;

        foreach ($segments as $segment) {
            $node = &$node[preg_match('/^\d+$/', $segment) === 1 ? (int) $segment : $segment];
        }

        if (is_array($node)) {
            unset($node['cache_control']);
        }

        unset($node);

        return $payload;
    }
}
