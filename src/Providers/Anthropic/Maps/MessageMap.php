<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Maps;

use Exception;
use Illuminate\Support\Arr;
use JsonException;
use Prism\Prism\Concerns\FiltersEmptyValues;
use Prism\Prism\Contracts\DeclaresCacheStability;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\Anthropic\Concerns\NormalizesCacheControl;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\Anthropic\Support\ConversationSystemMessages;
use Prism\Prism\Providers\Support\Payload;
use Prism\Prism\Support\CacheHints;
use Prism\Prism\Support\Json;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\Support\StepResultOrder;
use Prism\Prism\Support\StoredContentTypes;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\ToolCallWireIds;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

class MessageMap
{
    /** @var list<DroppedCacheMark>|null the drops of the mapping in progress */
    protected static ?array $dropped = null;

    /**
     * Each assistant message's appended `tool_use` blocks, by block index:
     * calls its stored blocks do not hold.
     *
     * @var WeakMap<AssistantMessage, array<int, true>>|null
     */
    protected static ?WeakMap $appendedBlocks = null;

    /**
     * Per stored turn, which of its calls each sent tool_use block records,
     * by block position: decided once, from the blocks as stored.
     *
     * @var WeakMap<AssistantMessage, array<int, int>>|null
     */
    protected static ?WeakMap $heldBlocks = null;

    /**
     * Per stored turn, its sent stored `tool_use` blocks that hold no call:
     * [id, whether a result can answer it]. Each must be answered by a
     * result; one under a call's id takes none.
     *
     * @var WeakMap<AssistantMessage, list<array{0: string, 1: bool}>>|null
     */
    protected static ?WeakMap $unheldCalls = null;

    /**
     * The calls of the mapping in progress whose unusable arguments are sent
     * empty beside their result (refuseStoredContentBeforePairing()).
     *
     * @var WeakMap<ToolCall, true>|null
     */
    protected static ?WeakMap $emptyArguments = null;

    /** Whether the mapping in progress met an unreadable stored tool_use under a call's id that holds no call. */
    protected static bool $standIn = false;

    /** Whether the latest refusal was of a stored call nothing answers. */
    protected static bool $refusedUnanswered = false;

    /** A key no stored block can carry, marking where a replayed block came from. */
    protected const RAW_INDEX = "\0prism_raw_index";

    use FiltersEmptyValues;
    use NormalizesCacheControl;

    /**
     * @param  array<int, Message>  $messages
     * @param  array<string, mixed>  $requestProviderOptions
     * @param  string|null  $model  the request's model; a SystemMessage in
     *                              `$messages` is refused without one
     * @return array<int, mixed>
     */
    public static function map(array $messages, array $requestProviderOptions = [], ?string $model = null): array
    {
        return self::mapWithDerivedMarks($messages, $requestProviderOptions, $model)[0];
    }

    /**
     * The mapped messages, the paths (relative to `messages`, e.g.
     * `3.content.1`) of every mark derived from a stability hint, and one
     * entry per mark stripped from replayed tool output.
     *
     * @param  array<int, Message>  $messages
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array{0: array<int, mixed>, 1: list<string>, 2: list<DroppedCacheMark>}
     */
    public static function mapWithDerivedMarks(array $messages, array $requestProviderOptions = [], ?string $model = null): array
    {
        $emptyArguments = self::refuseStoredContentBeforePairing(array_values($messages));
        $messages = StepResultOrder::messages(array_values($messages));
        // Every replayed tool output mark this mapping strips, for the send's
        // report; set for this call only.
        $outer = static::$dropped;
        static::$dropped = [];
        $outerStandIn = self::$standIn;
        self::$standIn = false;
        $outerEmptyArguments = self::$emptyArguments;
        self::$emptyArguments = $emptyArguments;

        try {
            [$mapped, $derived, $ranks, $appended] = self::mapAndDerive($messages, $requestProviderOptions, $model);

            // An unreadable stored tool_use under a call's id takes no
            // result, so nothing answers it: refused once the calls and
            // results have been checked, before the wire ids would count it.
            if (self::metStandIn()) {
                throw PrismException::unreplayableStoredContent();
            }

            $mapped = ToolCallWireIds::anthropic($mapped, $ranks, $appended);
            ToolCallIds::refuseDuplicatesInBlocks($mapped);
            // Last, once every other check has passed.
            self::refuseUnansweredStoredCalls($messages);

            return [$mapped, $derived, static::$dropped ?? []];
        } finally {
            static::$dropped = $outer;
            self::$standIn = $outerStandIn;
            self::$emptyArguments = $outerEmptyArguments;
        }
    }

    /**
     * @param  SystemMessage[]  $messages
     * @return array<int, mixed>
     */
    public static function mapSystemMessages(array $messages): array
    {
        return self::mapSystemMessagesWithDerivedMarks($messages)[0];
    }

    /**
     * The system blocks, and the indexes of marks derived from hints.
     *
     * `withCacheHint()` on a system prompt places the system breakpoint the
     * same way it does on messages: after the last STABLE prompt before the
     * first VOLATILE one, unless that block already carries an explicit mark.
     *
     * @param  SystemMessage[]  $messages
     * @return array{0: array<int, mixed>, 1: list<string>}
     */
    public static function mapSystemMessagesWithDerivedMarks(array $messages): array
    {
        $messages = array_values($messages);
        $blocks = array_map(self::mapSystemMessage(...), $messages);
        $breakpoint = null;

        foreach ($messages as $index => $message) {
            $stability = $message->cacheStability();

            if ($stability === CacheStability::Volatile) {
                break;
            }

            if ($stability === CacheStability::Stable) {
                $breakpoint = $index;
            }
        }

        if ($breakpoint === null || isset($blocks[$breakpoint]['cache_control'])) {
            return [$blocks, []];
        }

        $blocks[$breakpoint]['cache_control'] = Arr::whereNotNull([
            'type' => 'ephemeral',
            'ttl' => self::hintTtl($messages[$breakpoint]->cacheTtl()),
        ]);

        return [$blocks, [(string) $breakpoint]];
    }

    /**
     * The stored calls of the messages as the caller handed them in, before
     * any pending call is resolved: a stored call that nothing the caller
     * gave answers is refused, whatever result the run would add for its
     * call. Every other refusal is left to the request as it is sent.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    public static function refuseUnansweredAsHandedIn(array $messages): void
    {
        self::$refusedUnanswered = false;

        try {
            self::mapWithDerivedMarks($messages);
        } catch (PrismException $e) {
            if (self::wasRefusedUnanswered()) {
                throw $e;
            }
        } finally {
            self::$refusedUnanswered = false;
        }
    }

    /**
     * One refusal order over the whole request: a stored id that cannot be
     * sent first, then stored content that cannot be read as stored, before
     * any call or result is paired; a stored call nothing answers is refused
     * last (refuseUnansweredStoredCalls()).
     *
     * A call whose arguments cannot be used, on a turn with stored content
     * that does not hold it, is compared with nothing. When a stored
     * tool_use anywhere in the request carries its id it is refused as a
     * call with malformed arguments; when none does and a result of its turn
     * answers it, it is sent with empty arguments beside that result. One
     * nothing answers is refused where it is appended.
     *
     * @param  list<Message>  $messages
     * @return WeakMap<ToolCall, true> the calls sent with empty arguments
     *
     * @throws PrismException `invalid_tool_call_id`, `unreplayable_stored_content`, `malformed_tool_call_arguments`
     */
    protected static function refuseStoredContentBeforePairing(array $messages): WeakMap
    {
        $stored = [];

        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage) {
                continue;
            }

            $blocks = $message->additionalContent['content_blocks'] ?? null;

            if (is_array($blocks)) {
                $stored[] = [$blocks, true, $message];
            } elseif (is_array($message->additionalContent['thinking_blocks'] ?? null)) {
                $stored[] = [$message->additionalContent['thinking_blocks'], false, $message];
            }
        }

        foreach ($stored as [$blocks, $isContent]) {
            if (! $isContent) {
                continue;
            }

            // An id that cannot be paired is refused wherever the block sits,
            // including before a fallback block that replay drops it with.
            foreach ($blocks as $block) {
                if (is_array($block) && in_array($block['type'] ?? null, ['tool_use', 'server_tool_use', 'mcp_tool_use'], true)
                    && array_key_exists('id', $block) && ! ReplayGuards::isWellFormedId($block['id'])) {
                    throw PrismException::invalidToolCallId();
                }
            }

            // Only what replay sends is paired: read as forReplay() keeps it.
            $kept = array_filter($blocks, is_array(...)) === $blocks ? ContentBlocks::forReplay($blocks) : $blocks;

            foreach ($kept as $block) {
                if (! is_array($block)) {
                    continue;
                }

                ToolCallIds::assertSendableIn($block);
                $type = $block['type'] ?? null;

                if (($type === 'tool_use' && array_key_exists('id', $block) && ! ReplayGuards::isWellFormedId($block['id']))
                    || ($type === 'tool_result' && array_key_exists('tool_use_id', $block) && ! ReplayGuards::isWellFormedId($block['tool_use_id']))) {
                    throw PrismException::invalidToolCallId();
                }
            }
        }

        foreach ($stored as [$blocks, $isContent]) {
            if ($isContent) {
                ReplayGuards::refuseAmbiguousStoredContent($blocks);
            }

            // A stored block never carries a role: roles belong to messages,
            // and a block holding one is no block Anthropic sent.
            foreach ($blocks as $block) {
                if (is_array($block) && array_key_exists('role', $block)) {
                    throw PrismException::unreplayableStoredContent();
                }
            }
        }

        // Every id a stored tool_use claims, anywhere in the request.
        $claimed = [];

        foreach ($stored as [$blocks, $isContent]) {
            foreach ($isContent ? $blocks : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && is_string($block['id'] ?? null)) {
                    $claimed[$block['id']] = true;
                }
            }
        }

        /** @var WeakMap<ToolCall, true> $emptyArguments */
        $emptyArguments = new WeakMap;
        $claimedUnusable = null;
        $unusableIds = [];

        foreach ($stored as [$blocks, $isContent, $message]) {
            if (! $isContent) {
                continue;
            }

            $held = self::storedHolding(array_values($blocks), $message)[0];

            foreach (array_values($message->toolCalls) as $index => $toolCall) {
                if (isset($held[$index])) {
                    continue;
                }
                if (! $toolCall->hadMalformedArguments()) {
                    continue;
                }
                $unusableIds[$toolCall->id] = true;

                if (isset($claimed[$toolCall->id])) {
                    $claimedUnusable ??= $toolCall;
                } elseif (self::isAnsweredAfter($messages, $message, $toolCall)) {
                    $emptyArguments[$toolCall] = true;
                }
            }
        }

        foreach ($stored as [$blocks, $isContent, $message]) {
            if ($isContent) {
                self::refuseStoredCallsUnderAnotherName($blocks, $message, $unusableIds);
            }
        }

        $claimedUnusable?->assertUsableArguments();

        foreach ($stored as [$blocks, $isContent, $message]) {
            if ($isContent) {
                self::refuseUnreadableStoredCalls(array_values($blocks), $message);
            }
        }

        foreach ($stored as [$blocks, $isContent, $message]) {
            if ($isContent) {
                self::refuseStoredCallsNoCallHolds(array_values($blocks), $message);
            }
        }

        return $emptyArguments;
    }

    /**
     * Stored blocks are sent in place of the turn's calls, so each stored
     * tool_use replay sends must BE one of them: a call of the turn with its
     * id, tool name and arguments, no two blocks holding one call. A turn
     * whose calls share an id cannot say which call a block is. Anything
     * else tells the provider something about the turn that is not what it
     * was: refused. A block whose input cannot be read is refused as such.
     *
     * @param  list<mixed>  $raw
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    protected static function refuseStoredCallsNoCallHolds(array $raw, AssistantMessage $owner): void
    {
        $ids = array_map(fn (ToolCall $toolCall): string => $toolCall->id, array_values($owner->toolCalls));

        if (count($ids) !== count(array_unique($ids))) {
            throw PrismException::unreplayableStoredContent();
        }

        $holding = self::storedHolding($raw, $owner)[1];
        $marked = [];

        foreach ($raw as $index => $block) {
            if (is_array($block)) {
                $marked[] = [...$block, self::RAW_INDEX => $index];
            }
        }

        foreach (ContentBlocks::forReplay($marked) as $block) {
            $from = $block[self::RAW_INDEX];
            /** @var array<string, mixed> $stored */
            $stored = $raw[$from];
            if (($stored['type'] ?? null) !== 'tool_use') {
                continue;
            }
            if (isset($holding[$from])) {
                continue;
            }
            // An id that cannot be paired is refused as such, first.
            if (! ReplayGuards::isWellFormedId($stored['id'] ?? null)) {
                continue;
            }

            $input = $stored['input'] ?? null;

            if (is_array($input) || is_object($input) || (is_string($input) && ! (new ToolCall('', '', $input))->hasMalformedArguments())) {
                throw PrismException::unreplayableStoredContent();
            }
        }
    }

    /**
     * Whether a result of the turn after $owner, before the next user or
     * assistant message, answers the call.
     *
     * @param  list<Message>  $messages
     */
    protected static function isAnsweredAfter(array $messages, AssistantMessage $owner, ToolCall $toolCall): bool
    {
        $after = false;

        foreach ($messages as $message) {
            if ($message === $owner) {
                $after = true;

                continue;
            }

            if (! $after) {
                continue;
            }

            if (! $message instanceof ToolResultMessage) {
                return false;
            }

            foreach ($message->toolResults as $toolResult) {
                if ($toolResult->toolCallId === $toolCall->id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A stored tool_use under the id of a call of its turn, under a tool name
     * no call of that id has, records a call the turn did not make: refused
     * as stored content, before its arguments are compared with anything.
     * The id of a call whose arguments cannot be used is compared with
     * nothing here.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, true>  $unusableIds
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    protected static function refuseStoredCallsUnderAnotherName(array $blocks, AssistantMessage $owner, array $unusableIds = []): void
    {
        $names = [];

        foreach ($owner->toolCalls as $toolCall) {
            if (! isset($unusableIds[$toolCall->id])) {
                $names[$toolCall->id][$toolCall->name] = true;
            }
        }

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            if (! is_string($block['id'] ?? null)) {
                continue;
            }
            if (! isset($names[$block['id']])) {
                continue;
            }
            if (! is_string($block['name'] ?? null) || ! isset($names[$block['id']][$block['name']])) {
                throw PrismException::unreplayableStoredContent();
            }
        }
    }

    /**
     * A stored tool_use that records no call of its turn and whose input
     * cannot be read has nothing to send in its place: refused as a call
     * with malformed arguments, under a call's id or not. A call's own
     * record holds it whatever its input, as mapAssistantContentBlocks()
     * reads it, and is sent.
     *
     * @param  list<mixed>  $raw
     *
     * @throws PrismException `malformed_tool_call_arguments`
     */
    protected static function refuseUnreadableStoredCalls(array $raw, AssistantMessage $owner): void
    {
        $callIds = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $owner->toolCalls);
        $holding = self::storedHolding($raw, $owner)[1];

        foreach ($raw as $from => $block) {
            /** @var array<string, mixed> $block */
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            if (isset($holding[$from])) {
                continue;
            }
            if (! array_key_exists('input', $block) && in_array($block['id'] ?? null, $callIds, true)) {
                continue;
            }

            $input = $block['input'] ?? null;

            if (! is_array($input) && ! is_object($input) && (! is_string($input) || (new ToolCall('', '', $input))->hasMalformedArguments())) {
                throw PrismException::malformedToolCallArguments(is_string($block['name'] ?? null) ? $block['name'] : '', new JsonException('The stored input cannot be read.'));
            }
        }
    }

    /**
     * Which calls of the turn its stored tool_use blocks hold, by call index,
     * and which blocks hold one, by block index: read as
     * mapAssistantContentBlocks() reads them.
     *
     * @param  list<mixed>  $raw
     * @return array{0: array<int, true>, 1: array<int, true>}
     */
    protected static function storedHolding(array $raw, AssistantMessage $owner): array
    {
        $marked = [];

        foreach ($raw as $index => $block) {
            if (is_array($block)) {
                $marked[] = [...$block, self::RAW_INDEX => $index];
            }
        }

        $calls = array_values($owner->toolCalls);
        $taken = [];
        $holding = [];

        foreach (ContentBlocks::forReplay($marked) as $block) {
            $from = $block[self::RAW_INDEX];
            /** @var array<string, mixed> $stored */
            $stored = $raw[$from];

            if (($stored['type'] ?? null) === 'tool_use' && is_string($stored['id'] ?? null)) {
                $call = ToolCallWireIds::storedCallOf($calls, $taken, $stored['id'], $stored['input'] ?? null, null, is_string($stored['name'] ?? null) ? $stored['name'] : null);

                if ($call !== null) {
                    $taken[$call] = true;
                    $holding[$from] = true;
                }
            }
        }

        return [$taken, $holding];
    }

    /** Whether the latest mapping refused a stored call nothing answers. */
    protected static function wasRefusedUnanswered(): bool
    {
        return self::$refusedUnanswered;
    }

    /** Whether mapping met an unreadable stored tool_use under a call's id that holds no call. */
    protected static function metStandIn(): bool
    {
        return self::$standIn;
    }

    /**
     * @param  array<int, Message>  $messages
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array{0: array<int, mixed>, 1: list<string>, 2: array<string, int>, 3: array<string, true>}
     */
    protected static function mapAndDerive(array $messages, array $requestProviderOptions, ?string $model): array
    {

        self::assertConversationSystemMessages($messages, $model);

        // Cache hints are placed before empty assistant turns are dropped: the
        // hint reads a message's position, and dropping first would shift it.
        $hinted = self::applyCacheHints($messages, array_map(
            fn (Message $message): array => self::mapMessage($message, $requestProviderOptions),
            $messages
        ), $breakpoint);

        // Where the hint's mark landed is known HERE, out of band. Nothing in
        // the payload marks it, so no content -- tool output included -- can
        // pass for a mark Prism placed, and nothing in the payload is rewritten.
        $derivedPath = $breakpoint === null ? null : self::derivedMarkPath($hinted, $breakpoint);
        $mappedMessages = self::withoutEmptyAssistantMessages($hinted);
        [$ranks, $appended] = self::callRanks($messages, $hinted);

        if (isset($requestProviderOptions['tool_result_cache_type'])) {
            $lastToolResultIndex = null;

            for ($i = count($mappedMessages) - 1; $i >= 0; $i--) {
                if ($mappedMessages[$i]['role'] === 'user' &&
                    isset($mappedMessages[$i]['content'][0]['type']) &&
                    $mappedMessages[$i]['content'][0]['type'] === 'tool_result') {
                    $lastToolResultIndex = $i;
                    break;
                }
            }

            if ($lastToolResultIndex !== null) {
                $lastContent = &$mappedMessages[$lastToolResultIndex]['content'];
                $lastBlock = count($lastContent) - 1;
                $lastContent[$lastBlock]['cache_control'] = [
                    'type' => $requestProviderOptions['tool_result_cache_type'],
                ];
                unset($lastContent);

                // An explicit option that lands on the hinted block replaces it.
                if ($derivedPath === $lastToolResultIndex.'.content.'.$lastBlock) {
                    $derivedPath = null;
                }
            }
        }

        // Judged on the FINAL list: dropping an empty assistant turn changes
        // what a system message follows.
        self::assertSystemMessagePlacement($mappedMessages);

        return [$mappedMessages, $derivedPath === null ? [] : [$derivedPath], $ranks, $appended];
    }

    /**
     * Each `tool_use` block's place among its message's tool calls, by
     * `<message>.<block>` path in the list withoutEmptyAssistantMessages()
     * returns: a block records the call with its id and input. Calls sharing
     * an id are then named and answered in message order. Results are
     * checked against the calls they answer in that order.
     *
     * @param  array<int, Message>  $messages
     * @param  array<int, array<string, mixed>>  $hinted  one mapped message per message
     * @return array{0: array<string, int>, 1: array<string, true>} the ranks, and the paths of appended blocks
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected static function callRanks(array $messages, array $hinted): array
    {
        $ranks = [];
        $appended = [];
        $answering = [];
        $answered = [];
        $shared = [];
        $at = 0;

        foreach ($hinted as $index => $mapped) {
            if ($mapped['role'] === 'assistant' && $mapped['content'] === []) {
                continue;
            }

            $message = $messages[$index];

            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $answering = array_values($message->toolCalls);
                $answered = [];
                $taken = [];
                $shared = self::sharedCallIds(is_array($mapped['content']) ? $mapped['content'] : []);
                $recorded = self::$heldBlocks[$message] ?? null;

                foreach (is_array($mapped['content']) ? $mapped['content'] : [] as $block => $content) {
                    if (! is_array($content)) {
                        continue;
                    }
                    if (($content['type'] ?? null) !== 'tool_use') {
                        continue;
                    }
                    if (! is_string($content['id'] ?? null)) {
                        continue;
                    }
                    // A stored turn's blocks were tied once, as stored.
                    $held = $recorded !== null
                        ? ($recorded[$block] ?? null)
                        : ToolCallWireIds::storedCallOf($answering, $taken, $content['id'], $content['input'] ?? null);

                    if ($held !== null) {
                        $taken[$held] = true;
                        $ranks[$at.'.'.$block] = $held;

                        if (isset(self::$appendedBlocks[$message][$block])) {
                            $appended[$at.'.'.$block] = true;
                        }
                    }
                }
            }

            if ($message instanceof ToolResultMessage) {
                $landed = $answered;
                ToolCallWireIds::assertResultsAnswer($answering, $message->toolResults, $answered);
                self::assertNamesOfSharedIds($answering, $message->toolResults, $shared, $landed);
            }

            $at++;
        }

        return [$ranks, $appended];
    }

    /**
     * The ids more than one call block of a message holds, whatever their
     * kind: a client call and a server call can share one.
     *
     * @param  array<array-key, mixed>  $content
     * @return array<string, true>
     */
    protected static function sharedCallIds(array $content): array
    {
        $seen = [];
        $shared = [];

        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (! ToolCallWireIds::isAnthropicCall($block['type'] ?? null)) {
                continue;
            }
            if (! is_string($block['id'] ?? null)) {
                continue;
            }
            if (isset($seen[$block['id']])) {
                $shared[$block['id']] = true;
            }

            $seen[$block['id']] = true;
        }

        return $shared;
    }

    /**
     * Refuses a result whose tool name is not the name of the client call it
     * answers in order, where its id is held by more than one call block (a
     * server call's among them). A result without a name contradicts
     * nothing.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<int, ToolResult>  $toolResults
     * @param  array<string, true>  $shared
     * @param  array<array-key, int>  $answered  results per id before these
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected static function assertNamesOfSharedIds(array $toolCalls, array $toolResults, array $shared, array $answered): void
    {
        foreach ($toolResults as $toolResult) {
            $id = $toolResult->toolCallId;
            $k = $answered[$id] ?? 0;
            $answered[$id] = $k + 1;
            if (! isset($shared[$id])) {
                continue;
            }
            if ($toolResult->toolName === '') {
                continue;
            }

            $calls = array_values(array_filter($toolCalls, fn (ToolCall $toolCall): bool => $toolCall->id === $id));

            if (isset($calls[$k]) && $calls[$k]->name !== $toolResult->toolName) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }
        }
    }

    /**
     * A SystemMessage inside `messages` is a mid-conversation operator
     * message, which only some models accept. Everything that would make the
     * provider refuse it is refused here first, before anything is sent.
     *
     * @param  array<int, Message>  $messages
     */
    protected static function assertConversationSystemMessages(array $messages, ?string $model): void
    {
        foreach ($messages as $index => $message) {
            if (! $message instanceof SystemMessage) {
                continue;
            }

            if ($model === null || ! ConversationSystemMessages::supports($model)) {
                throw PrismException::coded('unknown_message_type', sprintf(
                    'Anthropic model %s does not accept a SystemMessage inside messages (position %d). Use withSystemPrompt or withSystemPrompts, or ask Provider::acceptsSystemMessagesInConversation() first.',
                    $model ?? '(unknown)',
                    $index,
                ));
            }

            if (trim($message->content) === '') {
                throw PrismException::coded('invalid_system_message', "Anthropic: the SystemMessage at position {$index} has no content.");
            }

            if ($message->providerOptions('cacheType') !== null) {
                throw PrismException::coded('invalid_system_message', "Anthropic: a SystemMessage inside messages cannot carry a cache breakpoint (position {$index}). Mark the user turn before it instead.");
            }

            $clearAt = $message->providerOptions('clearAt');

            if ($clearAt !== null && $clearAt !== 'next_user_message') {
                throw PrismException::coded('invalid_system_message', "Anthropic: clearAt on the SystemMessage at position {$index} must be 'next_user_message'.");
            }
        }
    }

    /**
     * A mid-conversation system message follows a user turn (or an assistant
     * turn ending in a server tool call), and is either the last entry or is
     * followed by an assistant turn.
     *
     * @param  array<int, array<string, mixed>>  $mapped
     */
    protected static function assertSystemMessagePlacement(array $mapped): void
    {
        foreach ($mapped as $index => $message) {
            if (($message['role'] ?? null) !== 'system') {
                continue;
            }

            $previous = $mapped[$index - 1] ?? null;
            $next = $mapped[$index + 1] ?? null;

            $followsUser = is_array($previous) && (
                ($previous['role'] ?? null) === 'user'
                || (($previous['role'] ?? null) === 'assistant' && self::endsInServerToolUse($previous))
            );

            if (! $followsUser) {
                throw PrismException::coded('misplaced_system_message', "Anthropic: a SystemMessage inside messages must follow a user message, and the one at position {$index} does not.");
            }

            if ($next !== null && ($next['role'] ?? null) !== 'assistant') {
                throw PrismException::coded('misplaced_system_message', "Anthropic: a SystemMessage inside messages must be last or be followed by an assistant message, and the one at position {$index} is not.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected static function endsInServerToolUse(array $message): bool
    {
        $content = $message['content'] ?? null;

        if (! is_array($content) || $content === []) {
            return false;
        }

        $last = $content[array_key_last($content)];

        return is_array($last) && ($last['type'] ?? null) === 'server_tool_use';
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapConversationSystemMessage(SystemMessage $message): array
    {
        $clearAt = $message->providerOptions('clearAt');

        return [
            'role' => 'system',
            'content' => [['type' => 'text', 'text' => $message->content]],
            ...($clearAt === null ? [] : ['clear_at' => $clearAt]),
        ];
    }

    /**
     * The path, relative to `messages` AFTER empty assistant turns are
     * dropped, of the mark the stability hint placed on message $breakpoint.
     *
     * @param  array<int, array<string, mixed>>  $hinted  the mapped messages before the drop
     */
    protected static function derivedMarkPath(array $hinted, int $breakpoint): ?string
    {
        $block = null;

        foreach ($hinted[$breakpoint]['content'] ?? [] as $index => $candidate) {
            if (is_array($candidate) && isset($candidate['cache_control'])) {
                $block = $index;
            }
        }

        if ($block === null) {
            return null;
        }

        $kept = count(array_filter(
            array_slice($hinted, 0, $breakpoint),
            fn (array $message): bool => $message['role'] !== 'assistant' || $message['content'] !== []
        ));

        return $kept.'.content.'.$block;
    }

    /**
     * A hint's TTL in Anthropic's vocabulary: up to five minutes is the
     * default (no `ttl` key), anything longer is the one-hour entry.
     */
    protected static function hintTtl(?string $ttl): ?string
    {
        if ($ttl === null || $ttl === '') {
            return null;
        }

        return CacheHints::ttlToSeconds($ttl, default: 0) > 300 ? '1h' : null;
    }

    /**
     * An assistant turn with nothing to replay (a refusal before any output)
     * reads to the model as a reply it skipped, so it is left out.
     *
     * @param  array<int, array<string, mixed>>  $mappedMessages
     * @return array<int, array<string, mixed>>
     */
    protected static function withoutEmptyAssistantMessages(array $mappedMessages): array
    {
        return array_values(array_filter(
            $mappedMessages,
            fn (array $message): bool => $message['role'] !== 'assistant' || $message['content'] !== []
        ));
    }

    /**
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<string, mixed>
     */
    protected static function mapMessage(Message $message, array $requestProviderOptions = []): array
    {
        return match ($message::class) {
            UserMessage::class => self::mapUserMessage($message, $requestProviderOptions),
            AssistantMessage::class => self::mapAssistantMessage($message),
            ToolResultMessage::class => self::mapToolResultMessage($message),
            SystemMessage::class => self::mapConversationSystemMessage($message),
            default => throw new Exception('Could not map message type '.$message::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapSystemMessage(SystemMessage $systemMessage): array
    {
        return self::withoutEmptyValues([
            'type' => 'text',
            'text' => $systemMessage->content,
            'cache_control' => self::normalizeCacheControl($systemMessage),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapToolResultMessage(ToolResultMessage $message): array
    {
        $toolResults = $message->toolResults;
        $totalResults = count($toolResults);

        return [
            'role' => 'user',
            'content' => array_map(function (ToolResult $toolResult, int $index) use ($message, $totalResults): array {
                // Only add cache_control to the last tool result
                $isLastResult = $index === $totalResults - 1;

                // Payload::compact, not withoutEmptyValues: a tool result
                // may be the integer 0, which is real output.
                ToolCallIds::assertSendable($toolResult->toolCallId);

                return Payload::compact([
                    'type' => 'tool_result',
                    'tool_use_id' => $toolResult->toolCallId,
                    'content' => $toolResult->wireResult(),
                    // The caller's own mark, set through the request's cache
                    // API, sits on the tool_result block and is kept.
                    'cache_control' => $isLastResult ? self::normalizeCacheControl($message) : null,
                ]);
            }, $toolResults, array_keys($toolResults)),
        ];
    }

    /**
     * Server and MCP tool results replayed from a stored assistant turn are
     * tool output too, including a mark on the result block itself: it came
     * with the stored content, not through the request's cache API. Every
     * other replayed block loses a block-level mark for the same reason (in
     * one run, step 1's reply is replayed into step 2). Runs before the
     * caller's own mark is applied, so that mark is kept.
     *
     * A block is a tool result by its position, not by its type name alone:
     * it is one when it was stored as a provider tool result ($results), when
     * it answers a call (it has a `tool_use_id` key), or when its type is
     * `tool_result` or ends in `_tool_result`. Every mark inside one goes, at
     * any depth and in any ASCII case, and is reported. A tool call (a type
     * ending in `_use`) is tool output too, all but its `input`, which is
     * sent as it ran; its own block-level mark goes unreported unless it
     * also answers a call. Any other block loses only its own block-level
     * mark.
     *
     * @param  array<int, mixed>  $blocks
     * @param  array<int, true>  $results  the indexes stored as provider tool results
     * @return array<int, mixed>
     */
    protected static function replayedToolOutputWithoutMarks(array $blocks, AssistantMessage $owner, array $results = []): array
    {
        // Stored blocks are arrays (an object block is refused earlier, by
        // ContentBlocks); what they hold may be objects, and the walk reads those.
        foreach ($blocks as $index => $block) {
            // The type decides what is checked below, and the ids what the
            // provider pairs; each must read one way only, or nothing is sent.
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            StoredContentTypes::assertUnambiguous($type);
            ToolCallIds::assertSendableIn($block);
            if (! is_string($type)) {
                continue;
            }
            $isCall = str_ends_with($type, '_use');
            $isResult = isset($results[$index])
                || array_key_exists('tool_use_id', $block)
                || $type === 'tool_result'
                || str_ends_with($type, '_tool_result');
            if (! $isResult && ! $isCall) {
                // A block-level mark on replayed content came from upstream,
                // never from the caller: only the caller's cacheType, applied
                // after this, places a breakpoint. Only the key goes; a
                // thinking block's signature and every other field are sent
                // as stored.
                if (array_key_exists('cache_control', $block)) {
                    unset($blocks[$index]['cache_control']);
                }

                continue;
            }

            // A tool call's own block-level mark, when it answers nothing,
            // goes like any other block's; everything else in a tool call or
            // a tool result is tool output, except a tool call's input,
            // which is sent as it ran.
            if (! $isResult) {
                unset($block['cache_control']);
            }

            $removed = 0;
            $stripped = [];

            foreach ($block as $key => $value) {
                if ($isCall && $key === 'input') {
                    $stripped[$key] = $value;
                } elseif (is_string($key) && strtolower($key) === 'cache_control') {
                    $removed++;
                } else {
                    $stripped[$key] = ToolOutputMarks::strip($value, $removed);
                }
            }

            $blocks[$index] = $stripped;
            $id = $block['tool_use_id'] ?? $block['id'] ?? null;
            $id = is_scalar($id) ? (string) $id : '';
            ToolOutputMarks::reportOnce($owner, $type, $id, $removed);

            for ($i = 0; $i < $removed && is_array(static::$dropped); $i++) {
                static::$dropped[] = DroppedCacheMark::toolOutput($type, $id);
            }
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<string, mixed>
     */
    protected static function mapUserMessage(UserMessage $message, array $requestProviderOptions = []): array
    {
        $cacheControl = self::normalizeCacheControl($message);

        return [
            'role' => 'user',
            'content' => self::cacheFinalContentBlock([
                self::withoutEmptyValues([
                    'type' => 'text',
                    'text' => $message->text(),
                ]),
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents(), requestProviderOptions: $requestProviderOptions),
            ], $cacheControl),
        ];
    }

    /**
     * A provider tool's input for replay. The API requires an object, so input
     * that is not one is sent empty rather than failing the whole request.
     * Input may be stored as JSON text, an array or an object.
     */
    protected static function providerToolInput(mixed $input): mixed
    {
        if (is_array($input) || is_object($input)) {
            try {
                $input = json_encode($input, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return new \stdClass;
            }
        }

        if (! is_string($input) || $input === '') {
            return new \stdClass;
        }

        $call = new ToolCall('', '', $input);

        if ($call->hasMalformedArguments()) {
            return new \stdClass;
        }

        try {
            $decoded = Json::decode($input, preservingContainerTypes: true);
        } catch (JsonException) {
            $decoded = $call->argumentsAsObject();
        }

        return $decoded === [] ? new \stdClass : $decoded;
    }

    /**
     * Whether a stored provider tool input is an object: a map (an empty
     * array included, as an empty object is held), an object, or text
     * holding one. Empty text and null mean none was stored, and the text
     * `[]` is how an empty input was once written.
     */
    protected static function isObjectInput(mixed $input): bool
    {
        if ($input === null || $input === '' || is_object($input)) {
            return true;
        }

        if (is_array($input)) {
            return $input === [] || ! array_is_list($input);
        }

        if (! is_string($input)) {
            return false;
        }

        $text = trim($input, " \t\n\r");

        return $text === '[]' || str_starts_with($text, '{');
    }

    /**
     * A stored provider tool entry as the block it records: an array as
     * stored, or a ProviderToolCall's data. Null for anything else.
     *
     * @return array<array-key, mixed>|null
     */
    protected static function storedProviderToolEntry(mixed $entry): ?array
    {
        if ($entry instanceof ProviderToolCall) {
            return $entry->data;
        }

        return is_array($entry) ? $entry : null;
    }

    /**
     * Replay precedence: `content_blocks` (the ordered response content) >
     * `thinking_blocks` > the legacy `thinking`/`thinking_signature` pair.
     *
     * @return array<string, mixed>
     */
    protected static function mapAssistantMessage(AssistantMessage $message): array
    {
        $cacheControl = self::normalizeCacheControl($message);

        // Every stored object read by key below, dropped or replayed, must
        // have keys that read one way only.
        foreach (['content_blocks', 'thinking_blocks', 'provider_tool_calls', 'provider_tool_results'] as $stored) {
            if (is_array($message->additionalContent[$stored] ?? null)) {
                foreach ($message->additionalContent[$stored] as $entry) {
                    StoredContentTypes::assertUnambiguousKeys(self::storedProviderToolEntry($entry) ?? $entry);
                }
            }
        }

        if (is_array($message->additionalContent['content_blocks'] ?? null)) {
            return self::mapAssistantContentBlocks($message->additionalContent['content_blocks'], $cacheControl, $message);
        }

        $content = self::mapAssistantThinking($message);

        if (isset($message->additionalContent['citations'])) {
            foreach ($message->additionalContent['citations'] as $part) {
                $content[] = self::withoutEmptyValues(CitationsMapper::mapToAnthropic($part));
            }
        } elseif ($message->content !== '') {
            $content[] = self::withoutEmptyValues([
                'type' => 'text',
                'text' => $message->content,
            ]);
        }

        $toolCalls = $message->toolCalls
            ? array_map(fn (ToolCall $toolCall): array => [
                'type' => 'tool_use',
                'id' => $toolCall->id,
                'name' => $toolCall->name,
                'input' => $toolCall->argumentsAsObject(),
            ], $message->toolCalls)
            : [];

        // A ProviderToolCall entry records the block it came from, a call or a
        // result; a result recorded there is replayed with the results below,
        // unless a stored result row already carries it.
        $storedResults = isset($message->additionalContent['provider_tool_results'])
            ? self::storedEntries($message->additionalContent['provider_tool_results'])
            : [];
        $resultIds = array_filter(array_map(
            fn (mixed $result): mixed => is_array($result) ? ($result['tool_use_id'] ?? null) : null,
            $storedResults,
        ), is_string(...));

        if (isset($message->additionalContent['provider_tool_calls'])) {
            foreach (self::storedEntries($message->additionalContent['provider_tool_calls']) as $entry) {
                $toolCall = self::storedProviderToolEntry($entry) ?? [];

                if ($entry instanceof ProviderToolCall) {
                    $type = $toolCall['type'] ?? null;
                    StoredContentTypes::assertUnambiguous($type);

                    if (str_ends_with((string) $type, '_tool_result')) {
                        if (! in_array($toolCall['tool_use_id'] ?? null, $resultIds, true)) {
                            $storedResults[] = $toolCall;
                            $resultIds[] = $toolCall['tool_use_id'] ?? null;
                        }

                        continue;
                    }

                    if ($type !== 'server_tool_use' && ! str_ends_with((string) $type, '_tool_use')) {
                        continue;
                    }
                }

                // Server-executed tool use only. A client `tool_use` here would
                // be a call no tool result was checked against.
                $toolCall += ['type' => 'server_tool_use'];
                ReplayGuards::refuseAmbiguousStoredContent([$toolCall]);

                if (! in_array($toolCall['type'], ContentBlocks::SERVER_TOOL_USE_TYPES, true)) {
                    throw PrismException::unreplayableStoredContent();
                }

                // Sent as it was received or not at all: a tool name that is
                // not text, or an input that is not an object, has no block.
                if (! is_string($toolCall['name'] ?? null) || $toolCall['name'] === ''
                    || (array_key_exists('input', $toolCall) && ! self::isObjectInput($toolCall['input']))) {
                    throw PrismException::unreplayableStoredContent();
                }

                $content[] = Payload::compact([
                    'type' => $toolCall['type'],
                    'id' => $toolCall['id'] ?? null,
                    'name' => $toolCall['name'],
                    'input' => self::providerToolInput($toolCall['input'] ?? null),
                ]);
            }
        }

        // Every stored provider tool result is tool output by where it was
        // stored. Its content is kept when it is an empty list: the API reads
        // an empty result list, not a missing one. A server tool's result
        // only, never a client `tool_result`.
        $results = [];

        foreach ($storedResults as $stored) {
            $toolResult = self::storedProviderToolEntry($stored) ?? [];
            ReplayGuards::refuseAmbiguousStoredContent([$toolResult]);

            if (! self::isServerToolResultType($toolResult['type'])) {
                throw PrismException::unreplayableStoredContent();
            }

            $results[count($content)] = true;
            $resultContent = $toolResult['content'] ?? null;
            $content[] = [
                ...Payload::compact([
                    'type' => $toolResult['type'],
                    'tool_use_id' => $toolResult['tool_use_id'] ?? null,
                ]),
                ...(is_array($resultContent) || is_object($resultContent) || ! in_array($resultContent, [null, '', false], true) ? ['content' => $resultContent] : []),
            ];
        }

        return [
            'role' => 'assistant',
            'content' => self::cacheFinalContentBlock(self::replayedToolOutputWithoutMarks(array_merge($content, $toolCalls), $message, $results), $cacheControl),
        ];
    }

    /**
     * Turn a portable stability declaration into Anthropic's breakpoint.
     *
     * THE RULE IS A DEFINITION, NOT A HEURISTIC. A breakpoint says "everything
     * before this is the same next turn", so it belongs after the last STABLE
     * message that precedes the first VOLATILE one. Deriving it means a caller
     * says what they know -- which parts change -- without counting markers or
     * learning that Anthropic allows four.
     *
     * Exactly one breakpoint is derived. It MERGES with marks the caller placed
     * rather than standing aside for them: it is skipped only when its own
     * block is already marked, and the breakpoint budget gives it up first if
     * the request would otherwise break Anthropic's limits. A volatile-first
     * conversation gets nothing, because nothing stable precedes it. A system
     * message inside the conversation never carries a mark.
     *
     * @param  array<int, Message>  $messages
     * @param  array<int, array<string, mixed>>  $mapped
     *
     * @param-out int|null  $placed  the index of the message the hint marked, if it marked one
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function applyCacheHints(array $messages, array $mapped, ?int &$placed = null): array
    {
        $messages = array_values($messages);
        $mapped = array_values($mapped);
        $breakpoint = null;
        $placed = null;

        foreach ($messages as $index => $message) {
            if (! $message instanceof DeclaresCacheStability) {
                continue;
            }

            $stability = $message->cacheStability();

            if ($stability === CacheStability::Volatile) {
                break;
            }

            if ($stability === CacheStability::Stable
                && ! $message instanceof SystemMessage
                && ($mapped[$index]['content'] ?? []) !== []) {
                $breakpoint = $index;
            }
        }

        if ($breakpoint === null || ! is_array($mapped[$breakpoint]['content'] ?? null)) {
            return $mapped;
        }

        foreach ($mapped[$breakpoint]['content'] as $block) {
            if (is_array($block) && isset($block['cache_control'])) {
                return $mapped;
            }
        }

        $hinted = $messages[$breakpoint];
        $ttl = $hinted instanceof DeclaresCacheStability ? self::hintTtl($hinted->cacheTtl()) : null;

        $mapped[$breakpoint]['content'] = self::cacheFinalContentBlock(
            $mapped[$breakpoint]['content'],
            Arr::whereNotNull(['type' => 'ephemeral', 'ttl' => $ttl]),
        );
        $placed = $breakpoint;

        return $mapped;
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<int, array<string, mixed>>
     */
    protected static function cacheFinalContentBlock(array $content, ?array $cacheControl): array
    {
        // One breakpoint per message, on its final block that can carry one
        // (thinking blocks cannot), never on every part.
        return $cacheControl === null ? $content : ContentBlocks::withCacheControl($content, $cacheControl);
    }

    /**
     * The stored blocks of a turn, then every call of the turn they do not
     * hold, so a tool result never goes out without its tool_use.
     *
     * A stored tool_use holds the call with its id and arguments, never by
     * name or position (ToolCallWireIds::storedCallOf()). A call no stored
     * block holds is appended after them, and refused when its arguments
     * cannot be used.
     *
     * @param  array<int, array<string, mixed>>  $contentBlocks
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<string, mixed>
     */
    protected static function mapAssistantContentBlocks(array $contentBlocks, ?array $cacheControl, AssistantMessage $owner): array
    {
        ReplayGuards::refuseAmbiguousStoredContent($contentBlocks);

        // Which call each stored tool_use records, read from the block as
        // stored: replay puts an empty placeholder where its input cannot be
        // read, and a placeholder never records a call.
        $marked = [];

        foreach (array_values($contentBlocks) as $index => $block) {
            $marked[] = [...$block, self::RAW_INDEX => $index];
        }

        $raw = array_values($contentBlocks);
        $kept = ContentBlocks::forReplay($marked);
        $taken = [];
        $held = [];
        $holding = [];
        $calls = array_values($owner->toolCalls);

        $sent = [];

        foreach ($kept as $at => $block) {
            $from = $block[self::RAW_INDEX];
            $sent[$from] = true;
            unset($kept[$at][self::RAW_INDEX]);
            $stored = $raw[$from];

            if (($stored['type'] ?? null) === 'tool_use' && is_string($stored['id'] ?? null)) {
                $call = ToolCallWireIds::storedCallOf($calls, $taken, $stored['id'], $stored['input'] ?? null, null, is_string($stored['name'] ?? null) ? $stored['name'] : null);

                if ($call !== null) {
                    $taken[$call] = true;
                    $held[$at] = $call;
                    $holding[$from] = true;

                    // A held block goes out with its call's own input, never
                    // the stored one: what was compared is what is sent.
                    if (! $calls[$call]->hadMalformedArguments()) {
                        $own = $calls[$call]->argumentsAsObject();

                        if (json_encode($kept[$at]['input'] ?? null) !== json_encode($own)) {
                            $kept[$at]['input'] = $own;
                        }
                    }
                }
            }
        }

        $content = self::replayedToolOutputWithoutMarks($kept, $owner);

        // A call no stored block holds is sent after them, and named after
        // them: the stored blocks keep the provider's ids.
        $appended = [];

        foreach ($calls as $index => $toolCall) {
            if (isset($taken[$index])) {
                continue;
            }

            // Unusable arguments no stored block claims, answered by a
            // result of the turn, are sent empty beside it.
            $empty = self::$emptyArguments?->offsetExists($toolCall) === true;

            if (! $empty) {
                $toolCall->assertUsableArguments();
            }

            $appended[count($content)] = true;
            $held[count($content)] = $index;
            $content[] = [
                'type' => 'tool_use',
                'id' => $toolCall->id,
                'name' => $toolCall->name,
                'input' => $empty ? new \stdClass : $toolCall->argumentsAsObject(),
            ];
        }

        // A stored tool_use whose input cannot be read, and which is not the
        // record of a call, has nothing to send in its place: refused, after
        // any call it leaves unheld has been refused. One with no input at
        // all and no call of its id has nothing to send either.
        $callIds = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $owner->toolCalls);
        $standIn = false;

        foreach ($raw as $from => $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            if (isset($holding[$from])) {
                continue;
            }
            if (! array_key_exists('input', $block) && in_array($block['id'] ?? null, $callIds, true)) {
                continue;
            }

            $input = $block['input'] ?? null;

            if (! is_array($input) && ! is_object($input) && (! is_string($input) || (new ToolCall('', '', $input))->hasMalformedArguments())) {
                // Under no call's id, a record with nothing to send. Under a
                // call's own id it takes no result, so nothing answers it:
                // refused once the other checks have passed.
                if (! in_array($block['id'] ?? null, $callIds, true)) {
                    throw PrismException::unreplayableStoredContent();
                }

                $standIn = true;
            }
        }

        $unheld = [];

        foreach ($raw as $from => $block) {
            // Only a block replay sends: one dropped (a declined fallback's
            // call) asks nothing of a result.
            // One under a call's id takes no result, so nothing answers it.
            if (($block['type'] ?? null) === 'tool_use' && isset($sent[$from]) && ! isset($holding[$from])
                && is_string($block['id'] ?? null) && $block['id'] !== '') {
                $unheld[] = [$block['id'], ! in_array($block['id'], $callIds, true)];
            }
        }

        if (! self::$unheldCalls instanceof WeakMap) {
            /** @var WeakMap<AssistantMessage, list<array{0: string, 1: bool}>> $unheldMap */
            $unheldMap = new WeakMap;
            self::$unheldCalls = $unheldMap;
        }

        self::$unheldCalls[$owner] = $unheld;

        if ($standIn) {
            self::$standIn = true;
        }

        if (! self::$heldBlocks instanceof WeakMap || ! self::$appendedBlocks instanceof WeakMap) {
            /** @var WeakMap<AssistantMessage, array<int, int>> $heldMap */
            $heldMap = new WeakMap;
            /** @var WeakMap<AssistantMessage, array<int, true>> $blocks */
            $blocks = new WeakMap;
            self::$heldBlocks ??= $heldMap;
            self::$appendedBlocks ??= $blocks;
        }

        self::$heldBlocks[$owner] = $held;
        self::$appendedBlocks[$owner] = $appended;

        // A client tool_result is never part of an assistant turn; a stored
        // tool_use's id must be one that can be paired.
        foreach ($content as $block) {
            $type = $block['type'] ?? null;

            if ($type === 'tool_result') {
                if (! ReplayGuards::isWellFormedId($block['tool_use_id'] ?? null)) {
                    throw PrismException::invalidToolCallId();
                }

                throw PrismException::unreplayableStoredContent();
            }

            if ($type === 'tool_use' && ! ReplayGuards::isWellFormedId($block['id'] ?? null)) {
                throw PrismException::invalidToolCallId();
            }
        }

        return [
            'role' => 'assistant',
            'content' => $cacheControl === null ? $content : ContentBlocks::withCacheControl($content, $cacheControl),
        ];
    }

    /**
     * A stored `tool_use` no call of its turn holds is a call no result was
     * checked against unless a result of that turn answers it: refused,
     * before anything runs or is sent.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    protected static function refuseUnansweredStoredCalls(array $messages): void
    {
        // A run of assistant turns is answered by the results after it.
        $pending = [];
        $answering = false;

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                if ($answering) {
                    if ($pending !== []) {
                        self::$refusedUnanswered = true;

                        throw PrismException::unreplayableStoredContent();
                    }

                    $answering = false;
                }

                if (self::$unheldCalls instanceof WeakMap && is_array($message->additionalContent['content_blocks'] ?? null)) {
                    $pending = [...$pending, ...(self::$unheldCalls[$message] ?? [])];
                }

                continue;
            }

            if ($message instanceof ToolResultMessage) {
                $answering = true;

                foreach ($message->toolResults as $toolResult) {
                    $pending = array_values(array_filter($pending, fn (array $block): bool => ! $block[1] || $block[0] !== $toolResult->toolCallId));
                }

                continue;
            }

            if ($pending !== []) {
                self::$refusedUnanswered = true;

                throw PrismException::unreplayableStoredContent();
            }
        }

        if ($pending !== []) {
            self::$refusedUnanswered = true;

            throw PrismException::unreplayableStoredContent();
        }
    }

    /**
     * A stored provider tool list: arrays as stored, or ProviderToolCall
     * entries.
     *
     * @return list<array<array-key, mixed>|ProviderToolCall>
     *
     * @throws PrismException `unreplayable_stored_content` for anything but a list of those
     */
    protected static function storedEntries(mixed $stored): array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            throw PrismException::unreplayableStoredContent();
        }

        foreach ($stored as $item) {
            if (! is_array($item) && ! $item instanceof ProviderToolCall) {
                throw PrismException::unreplayableStoredContent();
            }
        }

        /** @var list<array<array-key, mixed>|ProviderToolCall> $stored */
        return $stored;
    }

    protected static function isServerToolResultType(mixed $type): bool
    {
        return is_string($type) && $type !== 'tool_result' && str_ends_with($type, '_tool_result');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function mapAssistantThinking(AssistantMessage $message): array
    {
        if (is_array($message->additionalContent['thinking_blocks'] ?? null)) {
            // Replayed as stored, so only what may be there: thinking and
            // redacted thinking. Anything else would reach the provider unchecked.
            $blocks = array_values($message->additionalContent['thinking_blocks']);
            ReplayGuards::refuseAmbiguousStoredContent($blocks);

            foreach ($blocks as $block) {
                if (! in_array($block['type'] ?? null, ContentBlocks::THINKING_TYPES, true)) {
                    throw PrismException::unreplayableStoredContent();
                }
            }

            return $blocks;
        }

        if (isset($message->additionalContent['thinking']) && isset($message->additionalContent['thinking_signature'])) {
            // Replayed as a block built from them, so only two texts.
            if (! is_string($message->additionalContent['thinking']) || ! is_string($message->additionalContent['thinking_signature'])) {
                throw PrismException::unreplayableStoredContent();
            }

            return [[
                'type' => 'thinking',
                'thinking' => $message->additionalContent['thinking'],
                'signature' => $message->additionalContent['thinking_signature'],
            ]];
        }

        return [];
    }

    /**
     * @param  Image[]  $parts
     * @param  array<string, mixed>|null  $cacheControl
     * @return array<int, mixed>
     */
    protected static function mapImageParts(array $parts, ?array $cacheControl = null): array
    {
        return array_map(
            fn (Image $image): array => (new ImageMapper($image, $cacheControl))->toPayload(),
            $parts
        );
    }

    /**
     * @param  Document[]  $parts
     * @param  array<string, mixed>|null  $cacheControl
     * @param  array<string, mixed>  $requestProviderOptions
     * @return array<int, mixed>
     */
    protected static function mapDocumentParts(array $parts, ?array $cacheControl = null, array $requestProviderOptions = []): array
    {
        return array_map(
            fn (Document $document): array => (new DocumentMapper($document, $cacheControl, $requestProviderOptions))->toPayload(),
            $parts
        );
    }
}
