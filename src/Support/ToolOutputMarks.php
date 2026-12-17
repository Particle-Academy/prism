<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use ArrayIterator;
use ArrayObject;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use JsonException;
use JsonSerializable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;
use ReflectionClass;
use ReflectionMethod;
use ReflectionReference;
use SplObjectStorage;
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
     * How many values (arrays, objects and scalars, a shared one counted once
     * per place) tool output may hold as JSON; more is refused before
     * anything is sent. Far beyond any context window, so only output that
     * repeats the same nodes many times over reaches it.
     */
    public const MAX_NODES = 1_000_000;

    /**
     * Codepoints the log line writes as a lowercase \uXXXX, spelled out here
     * rather than left to json_encode: C0, DEL, C1 (with NEL and the 8-bit
     * CSI), the Arabic letter mark, the LRM/RLM marks, the line and paragraph
     * separators, the bidi embeddings and overrides, the bidi isolates and
     * the byte order mark. The same set as the tool-call id rules where they
     * overlap; the TypeScript and Python ports spell the same list.
     */
    public const LOG_ESCAPED = '\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}';

    /**
     * Tool results already reported, so a conversation read many times logs once.
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    protected static ?WeakMap $reported = null;

    /**
     * Copies made for one read, mapped to the object they were made from, so
     * a copy is reported as its original.
     *
     * @var WeakMap<object, object>|null
     */
    protected static ?WeakMap $origins = null;

    /**
     * Records that $copy stands for $original when marks are reported. Held
     * weakly: nothing outlives the copy.
     *
     * @internal
     */
    public static function derivedFrom(object $copy, object $original): void
    {
        if ($copy === $original) {
            return;
        }

        if (! static::$origins instanceof WeakMap) {
            /** @var WeakMap<object, object> $fresh */
            $fresh = new WeakMap;
            static::$origins = $fresh;
        }

        static::$origins[$copy] = $original;
    }

    /**
     * The tool result as every provider reads it, from Request::messages():
     * the same object when its output is plain data with no mark, otherwise a
     * resolved copy with the marks removed and reported. The caller's object is never changed.
     * The top level is a PHP array, so it is sent the way PHP sends an array.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function fromResult(ToolResult $toolResult, ?CacheMarkLedger $ledger = null): ToolResult
    {
        if (! is_array($toolResult->result)) {
            return $toolResult;
        }

        $removed = 0;
        $sawObject = false;
        $output = self::strip($toolResult->result, $removed, $sawObject);

        // Plain arrays and scalars run no code when encoded, so they are
        // returned as they are. Output holding an object or a PHP reference
        // is always the resolved copy: an object read again later
        // (jsonSerialize, an ArrayAccess) could answer differently from what
        // was checked here, and a reference can be written after it.
        $ledger?->recordToolOutput('tool_result', $toolResult->toolCallId, $removed);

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
     * any depth, and the number removed added to $removed. $sawObject is set
     * when the output holds an object or a PHP reference.
     *
     * Objects are read the way json_encode reads them (JsonSerializable first,
     * a backed enum as its value, an ArrayObject or ArrayIterator as its
     * storage, a date as its fields, otherwise the public properties of a
     * stdClass or an all-user class) and rebuilt as plain objects; any other
     * built-in class is refused, because json_encode would expand it outside
     * the caps below. So a mark inside one is
     * found too and `{}` stays `{}`. An object met more than once is resolved
     * once per call and every place gets that copy; its marks count once per
     * place. The result is rebuilt by value: nothing the caller holds is
     * changed, even through a PHP reference. The walk is iterative and stops at
     * MAX_DEPTH, which also ends any cycle, and at MAX_NODES, with a refusal
     * before anything is sent.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function strip(mixed $value, int &$removed, bool &$sawObject = false): mixed
    {
        $sawObject = $sawObject || is_object($value);
        // One read of the output: an object referenced from several places is
        // resolved once, and every reference gets that same stripped copy. A
        // fresh memo per call, so nothing read here is carried into the next read.
        $memo = new SplObjectStorage;
        // Values JSON would write, counting a shared node once per place.
        $nodes = 1;
        [$kind, $payload] = self::jsonNode($value);

        if ($kind === 'scalar') {
            return $payload;
        }

        // The frame being built is a local; $parents holds the frames above it.
        // Every level is a fresh copy, so nothing the caller holds is written.
        /** @var array{kind: string, items: array<array-key, mixed>, keys: list<array-key>, next: int, out: array<array-key, mixed>, key: array-key|null, source: object|null, removed: int, nodes: int, height: int} $frame */
        $frame = ['kind' => $kind, 'items' => $payload, 'keys' => array_keys($payload), 'next' => 0, 'out' => [], 'key' => null, 'source' => is_object($value) ? $value : null, 'removed' => $removed, 'nodes' => $nodes, 'height' => 1];
        /** @var list<array{kind: string, items: array<array-key, mixed>, keys: list<array-key>, next: int, out: array<array-key, mixed>, key: array-key|null, source: object|null, removed: int, nodes: int, height: int}> $parents */
        $parents = [];

        while (true) {
            if ($frame['next'] < count($frame['keys'])) {
                $key = $frame['keys'][$frame['next']];
                $frame['next']++;

                if ($key === 'cache_control') {
                    $removed++;

                    continue;
                }

                // A PHP reference lets code outside this read change the
                // value after it: output holding one is always the copy.
                $sawObject = $sawObject || is_object($frame['items'][$key]) || ReflectionReference::fromArrayElement($frame['items'], $key) instanceof ReflectionReference;
                $child = $frame['items'][$key];

                if (is_object($child) && $memo->offsetExists($child)) {
                    /** @var array{0: mixed, 1: int, 2: int, 3: int} $resolved */
                    $resolved = $memo[$child];

                    // The copy brings its own nesting: placed here it must
                    // still fit under MAX_DEPTH, as a walk of it would have.
                    if (count($parents) + 1 + $resolved[3] > self::MAX_DEPTH) {
                        throw self::tooDeep();
                    }

                    $frame['height'] = max($frame['height'], $resolved[3] + 1);
                    $frame['out'][$key] = $resolved[0];
                    $removed += $resolved[1];
                    $nodes = self::counted($nodes + $resolved[2]);

                    continue;
                }

                $nodes = self::counted($nodes + 1);
                [$childKind, $childPayload] = self::jsonNode($child);

                if ($childKind === 'scalar') {
                    $frame['out'][$key] = $childPayload;

                    if (is_object($child)) {
                        $memo[$child] = [$childPayload, 0, 1, 0];
                    }

                    continue;
                }

                if (count($parents) + 1 >= self::MAX_DEPTH) {
                    throw self::tooDeep();
                }

                $parents[] = $frame;
                $frame = ['kind' => $childKind, 'items' => $childPayload, 'keys' => array_keys($childPayload), 'next' => 0, 'out' => [], 'key' => $key, 'source' => is_object($child) ? $child : null, 'removed' => $removed, 'nodes' => $nodes, 'height' => 1];

                continue;
            }

            // An associative array is a JSON object; removing a mark must not
            // turn what is left into a JSON list.
            $isObject = $frame['kind'] === 'object' || (! array_is_list($frame['items']) && array_is_list($frame['out']));
            $built = $isObject ? (object) $frame['out'] : $frame['out'];

            if ($frame['source'] !== null) {
                $memo[$frame['source']] = [$built, $removed - $frame['removed'], $nodes - $frame['nodes'] + 1, $frame['height']];
            }

            $parent = array_pop($parents);

            if ($parent === null) {
                return $built;
            }

            $parent['height'] = max($parent['height'], $frame['height'] + 1);
            $parent['out'][$frame['key']] = $built;
            $frame = $parent;
        }
    }

    /**
     * One entry per mark the tool results in $messages would have stripped,
     * as `tool_output` drops. Complete on every call, and reports and logs
     * nothing: the log line is written where the marks are stripped.
     *
     * @param  array<int, mixed>  $messages
     * @return list<DroppedCacheMark>
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function droppedIn(array $messages): array
    {
        $dropped = [];

        foreach ($messages as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            foreach ($message->toolResults as $toolResult) {
                if (! is_array($toolResult->result)) {
                    continue;
                }

                $removed = 0;
                self::strip($toolResult->result, $removed);

                for ($i = 0; $i < $removed; $i++) {
                    $dropped[] = DroppedCacheMark::toolOutput('tool_result', $toolResult->toolCallId);
                }
            }
        }

        return $dropped;
    }

    /**
     * Tool output already sent through forWire(), as the JSON text a provider
     * that encodes it itself puts in the request. An encoding that fails
     * (invalid UTF-8) is refused rather than sent as nothing.
     *
     * @throws PrismException with code invalid_tool_output
     */
    public static function encoded(mixed $wireResult): string
    {
        try {
            return json_encode($wireResult, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw PrismException::coded('invalid_tool_output', 'Prism: tool output holds a value JSON cannot send: '.$e->getMessage());
        }
    }

    /**
     * One line per tool result, on the same channel as the marks the
     * Anthropic breakpoint budget drops, with the kind `tool_output`. The type
     * and id come from the model or the tool, so each is written as a JSON
     * string by quote(): no line break, control character, bidi control or
     * byte order mark from them reaches the log as itself.
     */
    public static function report(string $type, string $toolUseId, int $removed): void
    {
        if ($removed === 0) {
            return;
        }

        Log::warning(sprintf(
            'Prism: dropped %d %s cache breakpoint(s) from %s %s (tool output is data and never places a breakpoint).',
            $removed,
            self::KIND,
            self::quote($type),
            self::quote($toolUseId),
        ));
    }

    /**
     * $value as a JSON string for the log line: invalid UTF-8 replaced with
     * U+FFFD, `"` and the backslash escaped, every LOG_ESCAPED codepoint
     * written as a lowercase \uXXXX, and everything else (slashes, other
     * Unicode) left as it is.
     */
    public static function quote(string $value): string
    {
        // json_encode is used only to replace invalid UTF-8, the same way
        // on every PHP; the escaping below does not depend on it.
        $valid = json_decode((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $valid = is_string($valid) ? $valid : '';

        $escaped = preg_replace_callback(
            '/["\x5C]|['.self::LOG_ESCAPED.']/u',
            fn (array $match): string => match ($match[0]) {
                '"' => '\"',
                '\\' => '\\\\',
                default => sprintf('\u%04x', self::codepoint($match[0])),
            },
            $valid,
        );

        return '"'.$escaped.'"';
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

        // A copy made for one read (a stored turn rebuilt on every step)
        // reports as the message it was made from.
        for ($hops = 0; static::$origins instanceof WeakMap && isset(static::$origins[$owner]) && $hops < 64; $hops++) {
            $owner = static::$origins[$owner];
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

    protected static function tooDeep(): PrismException
    {
        return PrismException::coded('invalid_tool_output', sprintf(
            'Prism: tool output nests deeper than %d levels, or refers to itself, so it cannot be sent.',
            self::MAX_DEPTH,
        ));
    }

    /**
     * $nodes, refused past MAX_NODES: output small in memory can be huge as
     * JSON when it holds the same node many times over.
     *
     * @throws PrismException with code invalid_tool_output
     */
    protected static function counted(int $nodes): int
    {
        if ($nodes > self::MAX_NODES) {
            throw PrismException::coded('invalid_tool_output', sprintf(
                'Prism: tool output would be more than %d JSON values, so it cannot be sent.',
                self::MAX_NODES,
            ));
        }

        return $nodes;
    }

    /** The codepoint of one UTF-8 character of up to three bytes. */
    protected static function codepoint(string $character): int
    {
        $bytes = array_values((array) unpack('C*', $character));

        return match (count($bytes)) {
            1 => (int) $bytes[0],
            2 => (((int) $bytes[0] & 0x1F) << 6) | ((int) $bytes[1] & 0x3F),
            default => (((int) $bytes[0] & 0x0F) << 12) | (((int) $bytes[1] & 0x3F) << 6) | ((int) $bytes[2] & 0x3F),
        };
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

        if (is_float($value) && ! is_finite($value)) {
            throw PrismException::coded('invalid_tool_output', 'Prism: tool output holds INF or NAN, which JSON cannot send.');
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

        // An ArrayObject or ArrayIterator is read here rather than through
        // json_encode, which would expand everything below it at once, past
        // the memo, the depth cap and the count. json_encode writes its
        // storage as a JSON object, leaving out a wrapped object's protected
        // and private properties, or with STD_PROP_LIST its own public
        // properties. Both are read through the built-in methods, whatever a
        // subclass redefines, because that is what json_encode reads.
        if ($value instanceof ArrayObject || $value instanceof ArrayIterator) {
            $class = $value instanceof ArrayObject ? ArrayObject::class : ArrayIterator::class;

            if ((self::builtIn($class, 'getFlags', $value) & ArrayObject::STD_PROP_LIST) !== 0) {
                return ['object', get_object_vars($value)];
            }

            /** @var array<array-key, mixed> $storage */
            $storage = self::builtIn($class, 'getArrayCopy', $value);

            return ['object', self::withoutMangledKeys($storage)];
        }

        // A date is written as its public properties, then three fixed
        // values: json_encode of a plain copy gives exactly those three.
        if ($value instanceof DateTimeInterface) {
            /** @var array<string, string|int> $date */
            $date = json_decode((string) json_encode(DateTimeImmutable::createFromInterface($value)), true);

            return ['object', array_merge(get_object_vars($value), $date)];
        }

        // Any other built-in class serialises in its own way, all at once and
        // outside the caps above, so it is not sent at all.
        throw PrismException::coded('invalid_tool_output', sprintf(
            'Prism: tool output holds a %s, which is not one of the objects tool output may hold (plain objects, JsonSerializable objects, backed enums, dates, ArrayObject and ArrayIterator), so it cannot be sent.',
            get_debug_type($value),
        ));
    }

    /**
     * $storage without a wrapped object's protected and private properties,
     * whose names start with a NUL byte: json_encode leaves them out.
     *
     * @param  array<array-key, mixed>  $storage
     * @return array<array-key, mixed>
     */
    protected static function withoutMangledKeys(array $storage): array
    {
        return array_filter($storage, fn (int|string $key): bool => ! is_string($key) || ! str_starts_with($key, "\0"), ARRAY_FILTER_USE_KEY);
    }

    /**
     * $method as $class defines it, called on $value: a subclass's own
     * version is not what json_encode reads.
     *
     * @param  class-string  $class
     */
    protected static function builtIn(string $class, string $method, object $value): mixed
    {
        return (new ReflectionMethod($class, $method))->invoke($value);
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
