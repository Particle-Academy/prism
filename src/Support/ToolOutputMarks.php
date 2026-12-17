<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use BackedEnum;
use Illuminate\Support\Facades\Log;
use JsonException;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\ToolResult;
use ReflectionClass;
use stdClass;
use UnitEnum;
use WeakMap;

/**
 * Tool output is data. A `cache_control` inside what a tool returned would let
 * the tool's author, not the caller, place a prompt-cache breakpoint: on
 * Anthropic it spends the caller's budget of four or forces a refusal, and a
 * gateway (OpenRouter, Requesty, any OpenAI-compatible URL in front of a
 * Claude model) honours it on content parts too. So every provider sends tool
 * output through here, once, before mapping: each mark is removed, counted and
 * reported, and never counts toward anything. A mark the caller places through
 * the request's cache API is applied by the provider map after this, and kept.
 */
class ToolOutputMarks
{
    /** The kind written to the dropped-marks log. */
    public const KIND = 'tool_output';

    /**
     * How deep tool output may nest; deeper (or cyclic) output is refused.
     * Below json_encode's 512, leaving room for the request around it.
     */
    public const MAX_DEPTH = 480;

    /**
     * Tool results already reported, so a conversation read many times logs once.
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    protected static ?WeakMap $reported = null;

    /**
     * The tool result as every provider reads it, from Request::messages():
     * the same object when its output is plain data with no mark, otherwise a
     * resolved copy with the marks removed and reported. The caller's object is never changed.
     * The top level is a PHP array, so it is sent the way PHP sends an array.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function fromResult(ToolResult $toolResult): ToolResult
    {
        if (! is_array($toolResult->result)) {
            return $toolResult;
        }

        $removed = 0;
        $sawObject = false;
        $output = self::strip($toolResult->result, $removed, $sawObject);

        // Plain arrays and scalars run no code when encoded, so they are
        // returned as they are. Output holding an object is always the
        // resolved copy: an object read again later (jsonSerialize, an
        // ArrayAccess) could answer differently from what was checked here.
        if ($removed === 0 && ! $sawObject) {
            return $toolResult;
        }

        self::reportOnce($toolResult, 'tool_result', $toolResult->toolCallId, $removed);

        return new ToolResult(
            toolCallId: $toolResult->toolCallId,
            toolName: $toolResult->toolName,
            args: $toolResult->args,
            result: self::topLevel($output),
            toolCallResultId: $toolResult->toolCallResultId,
            artifacts: $toolResult->artifacts,
        );
    }

    /**
     * The tool result's output as a provider map sends it. Maps read this
     * even after fromResult(), so a message that reached a map some other
     * way is stripped too.
     *
     * @return int|float|string|array<array-key, mixed>|null
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function forWire(ToolResult $toolResult): int|float|string|array|null
    {
        if (! is_array($toolResult->result)) {
            return $toolResult->result;
        }

        $removed = 0;
        $output = self::strip($toolResult->result, $removed);
        self::reportOnce($toolResult, 'tool_result', $toolResult->toolCallId, $removed);

        return self::topLevel($output);
    }

    /**
     * $value as JSON would send it, with every `cache_control` key removed at
     * any depth, and the number removed added to $removed.
     *
     * Objects are read the way json_encode reads them (JsonSerializable first,
     * a backed enum as its value, a built-in class through json_encode itself,
     * otherwise public properties) and rebuilt as plain objects, so a mark
     * inside one is found too and `{}` stays `{}`. The result is rebuilt by
     * value: nothing the caller holds is changed, even through a PHP
     * reference. The walk is iterative and stops at MAX_DEPTH,
     * which also ends any cycle, with a refusal before anything is sent.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function strip(mixed $value, int &$removed, bool &$sawObject = false): mixed
    {
        $sawObject = $sawObject || is_object($value);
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

                $sawObject = $sawObject || is_object($frame['items'][$key]);
                [$childKind, $childPayload] = self::jsonNode($frame['items'][$key]);

                if ($childKind === 'scalar') {
                    $frame['out'][$key] = $childPayload;

                    continue;
                }

                if (count($parents) + 1 >= self::MAX_DEPTH) {
                    throw PrismException::coded('invalid_tool_output', sprintf(
                        'Prism: tool output nests deeper than %d levels, or refers to itself, so it cannot be sent.',
                        self::MAX_DEPTH,
                    ));
                }

                $parents[] = $frame;
                $frame = ['kind' => $childKind, 'items' => $childPayload, 'keys' => array_keys($childPayload), 'next' => 0, 'out' => [], 'key' => $key];

                continue;
            }

            // An associative array is a JSON object; removing a mark must not
            // turn what is left into a JSON list.
            $isObject = $frame['kind'] === 'object' || (! array_is_list($frame['items']) && array_is_list($frame['out']));
            $built = $isObject ? (object) $frame['out'] : $frame['out'];
            $parent = array_pop($parents);

            if ($parent === null) {
                return $built;
            }

            $parent['out'][$frame['key']] = $built;
            $frame = $parent;
        }
    }

    /**
     * One line per tool result, on the same channel as the marks the
     * Anthropic breakpoint budget drops, with the kind `tool_output`. The type
     * and id come from the model or the tool, so they are written
     * JSON-escaped: no line break or control character reaches the log.
     */
    public static function report(string $type, string $toolUseId, int $removed): void
    {
        if ($removed === 0) {
            return;
        }

        $escape = fn (string $value): string => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        Log::warning(sprintf(
            'Prism: dropped %d %s cache breakpoint(s) from %s %s (tool output is data and never places a breakpoint).',
            $removed,
            self::KIND,
            $escape($type),
            $escape($toolUseId),
        ));
    }

    /**
     * Reports marks removed from tool output once per owner and place: a
     * ToolResult, or a stored assistant turn whose server tool results are
     * replayed on every step of a tool loop.
     */
    public static function reportOnce(object $owner, string $type, string $toolUseId, int $removed): void
    {
        if ($removed === 0) {
            return;
        }

        if (! static::$reported instanceof WeakMap) {
            /** @var WeakMap<object, array<string, true>> $fresh */
            $fresh = new WeakMap;
            static::$reported = $fresh;
        }

        $place = $type."\0".$toolUseId;
        $seen = static::$reported[$owner] ?? [];

        if (isset($seen[$place])) {
            return;
        }

        $seen[$place] = true;
        static::$reported[$owner] = $seen;
        self::report($type, $toolUseId, $removed);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function topLevel(mixed $output): array
    {
        return is_object($output) ? get_object_vars($output) : (array) $output;
    }

    /**
     * The JSON type of $value and the data JSON would send for it.
     *
     * @return array{0: 'array'|'object', 1: array<array-key, mixed>}|array{0: 'scalar', 1: mixed}
     */
    protected static function jsonNode(mixed $value): array
    {
        for ($unwrap = 0; $value instanceof JsonSerializable; $unwrap++) {
            if ($unwrap === self::MAX_DEPTH) {
                throw PrismException::coded('invalid_tool_output', 'Prism: tool output serialises to itself, so it cannot be sent.');
            }

            $value = $value->jsonSerialize();
        }

        if (is_array($value)) {
            return ['array', $value];
        }

        if (! is_object($value)) {
            return ['scalar', $value];
        }

        if ($value instanceof BackedEnum) {
            return ['scalar', $value->value];
        }

        if ($value instanceof UnitEnum) {
            throw PrismException::coded('invalid_tool_output', 'Prism: tool output holds an enum with no value, which JSON cannot send.');
        }

        if (self::readsAsPublicProperties($value)) {
            return ['object', get_object_vars($value)];
        }

        // A built-in class (a date, an ArrayObject, ...) serialises in its
        // own way: ask json_encode for exactly that, then walk the plain data.
        try {
            $plain = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw PrismException::coded('invalid_tool_output', 'Prism: tool output holds an object JSON cannot send: '.$e->getMessage());
        }

        return is_object($plain) ? ['object', get_object_vars($plain)] : (is_array($plain) ? ['array', $plain] : ['scalar', $plain]);
    }

    /**
     * A stdClass, or an object whose classes are all user-defined: json_encode
     * sends exactly its public properties.
     */
    protected static function readsAsPublicProperties(object $value): bool
    {
        if ($value instanceof stdClass) {
            return true;
        }

        for ($class = new ReflectionClass($value); $class instanceof ReflectionClass; $class = $class->getParentClass()) {
            if ($class->isInternal()) {
                return false;
            }
        }

        return true;
    }
}
