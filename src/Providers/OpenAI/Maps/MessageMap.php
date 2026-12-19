<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Exception;
use JsonException;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\Support\StepResultOrder;
use Prism\Prism\Support\StoredContentTypes;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\Support\ToolCallWireIds;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

class MessageMap
{
    /** @var array<int, mixed> */
    protected array $mappedMessages = [];

    /** @var array<string, string> each call's call_id, by the call's id */
    protected array $callIds = [];

    /** @var array<string, array<string, true>> every call_id a call id was sent with */
    protected array $callIdSets = [];

    /** @var array<int, int> each call item's place in message order, by item index */
    protected array $ranks = [];

    /** How many calls the messages mapped so far hold. */
    protected int $callCount = 0;

    /** @var array<int, ToolCall> the calls of the latest assistant message that has any */
    protected array $answering = [];

    /** @var array<array-key, int> how many results named each call_id since */
    protected array $answered = [];

    /**
     * The stored function_call items of the latest run that hold no call,
     * not yet answered: [call_id, whether a result can answer it]. One under
     * a call's call_id takes no result.
     *
     * @var list<array{0: string, 1: bool}>
     */
    protected array $unheld = [];

    /** Whether an unreadable stored item under a call's call_id holds no call. */
    protected bool $standIn = false;

    /** Whether a stored call no call holds was left unanswered. */
    protected bool $unanswered = false;

    /** Whether the refusal was of a stored call nothing answers. */
    protected bool $refusedUnanswered = false;

    /** Whether results have been mapped since the latest assistant message. */
    protected bool $resultsSince = false;

    /**
     * The calls whose unusable arguments are sent empty beside their result
     * (refuseStoredContentBeforePairing()).
     *
     * @var WeakMap<ToolCall, true>
     */
    protected WeakMap $emptyArguments;

    /**
     * @param  array<int, Message>  $messages
     * @param  SystemMessage[]  $systemPrompts
     */
    public function __construct(
        protected array $messages,
        protected array $systemPrompts
    ) {
        $this->emptyArguments = self::refuseStoredContentBeforePairing($this->messages);
        // Responses answers a call by its call_id.
        $this->messages = StepResultOrder::messages(array_merge(
            $this->systemPrompts,
            $this->messages
        ), self::callIdOf(...), self::stepResultCallId(...));
    }

    /**
     * @return array<int, mixed>
     */
    public function __invoke(): array
    {
        array_map(
            $this->mapMessage(...),
            $this->messages
        );

        $this->refuseUnanswered();

        // An unreadable stored item under a call's call_id takes no result,
        // so nothing answers it: refused once the calls and results have
        // been checked, before the wire ids would count it.
        if ($this->standIn) {
            throw PrismException::unreplayableStoredContent();
        }

        $this->mappedMessages = ToolCallWireIds::responses($this->mappedMessages, $this->ranks);
        ToolCallIds::refuseDuplicatesInItems($this->mappedMessages);

        // Last, once every other check has passed.
        if ($this->unanswered) {
            $this->refusedUnanswered = true;

            throw PrismException::unreplayableStoredContent();
        }

        return $this->mappedMessages;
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
        $map = null;

        try {
            $map = new self($messages, []);
            $map();
        } catch (PrismException $e) {
            if ($map instanceof self && $map->refusedUnanswered) {
                throw $e;
            }
        }
    }

    /**
     * One refusal order over the whole request: a stored call_id or item id
     * that cannot be sent first, then stored content that cannot be read as
     * stored, before any call or result is paired; a stored call nothing
     * answers is refused last.
     *
     * A call whose arguments cannot be used, on a message with stored items
     * that do not hold it, is compared with nothing. When a stored
     * function_call anywhere in the request carries its call_id it is refused
     * as a call with malformed arguments; when none does and a result of its
     * turn answers it, it is sent with empty arguments beside that result.
     * One nothing answers is refused where it is appended.
     *
     * @param  array<int, Message>  $messages
     * @return WeakMap<ToolCall, true> the calls sent with empty arguments
     *
     * @throws PrismException `invalid_tool_call_id`, `unreplayable_stored_content`, `malformed_tool_call_arguments`
     */
    protected static function refuseStoredContentBeforePairing(array $messages): WeakMap
    {
        $stored = [];
        $owners = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && is_array($message->additionalContent['output_items'] ?? null) && $message->additionalContent['output_items'] !== []) {
                $stored[] = $message->additionalContent['output_items'];
                $owners[] = $message;
            }
        }

        foreach ($stored as $items) {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (! OutputItems::isReplayable($item)) {
                    continue;
                }
                $item = OutputItems::normalize($item);
                ToolCallIds::assertSendableIn($item);

                if (($item['type'] ?? null) !== 'function_call') {
                    continue;
                }

                if (! ReplayGuards::isWellFormedId($item['call_id'] ?? null)
                    || (array_key_exists('id', $item) && is_string($item['id']) && $item['id'] !== '' && ! ReplayGuards::isWellFormedId($item['id']))) {
                    throw PrismException::invalidToolCallId();
                }
            }
        }

        foreach ($stored as $items) {
            ReplayGuards::refuseAmbiguousStoredContent($items);

            foreach ($items as $item) {
                StoredContentTypes::assertUnambiguousKeys($item);
            }
        }

        // Every call_id a stored function_call claims, anywhere in the request.
        $claimed = [];

        foreach ($stored as $items) {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (! OutputItems::isReplayable($item)) {
                    continue;
                }
                $item = OutputItems::normalize($item);

                if (($item['type'] ?? null) === 'function_call' && is_string($item['call_id'] ?? null)) {
                    $claimed[$item['call_id']] = true;
                }
            }
        }

        /** @var WeakMap<ToolCall, true> $emptyArguments */
        $emptyArguments = new WeakMap;
        $claimedUnusable = null;
        $unusableIds = [];
        $messages = array_values($messages);

        foreach ($stored as $at => $items) {
            $held = self::storedHolding($items, $owners[$at]);

            foreach (array_values($owners[$at]->toolCalls) as $index => $toolCall) {
                if (isset($held[$index])) {
                    continue;
                }
                if (! $toolCall->hadMalformedArguments()) {
                    continue;
                }
                $unusableIds[self::callIdOf($toolCall)] = true;

                if (isset($claimed[self::callIdOf($toolCall)])) {
                    $claimedUnusable ??= $toolCall;
                } elseif (self::isAnsweredAfter($messages, $owners[$at], $toolCall)) {
                    $emptyArguments[$toolCall] = true;
                }
            }
        }

        foreach ($stored as $at => $items) {
            self::refuseStoredCallsUnderAnotherName($items, $owners[$at], $unusableIds);
        }

        $claimedUnusable?->assertUsableArguments();

        foreach ($stored as $at => $items) {
            self::refuseUnreadableStoredCalls($items, $owners[$at]);
        }

        foreach ($stored as $at => $items) {
            self::refuseStoredCallsNoCallHolds($items, $owners[$at]);
        }

        return $emptyArguments;
    }

    /**
     * Stored items are sent in place of the turn's calls, so each stored
     * function_call must BE one of them: a call of the turn with its
     * call_id, tool name and arguments, no two items holding one call. A
     * turn whose calls share a call_id cannot say which call an item is.
     * Anything else tells the provider something about the turn that is not
     * what it was: refused. An item whose arguments cannot be read is
     * refused as such.
     *
     * @param  array<array-key, mixed>  $items
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    protected static function refuseStoredCallsNoCallHolds(array $items, AssistantMessage $owner): void
    {
        $toolCalls = array_values($owner->toolCalls);
        $callIds = array_map(self::callIdOf(...), $toolCalls);

        if (count($callIds) !== count(array_unique($callIds))) {
            throw PrismException::unreplayableStoredContent();
        }

        $taken = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! OutputItems::isReplayable($item)) {
                continue;
            }
            $item = OutputItems::normalize($item);
            if (($item['type'] ?? null) !== 'function_call') {
                continue;
            }
            // A call_id that cannot be paired is refused as such, first.
            if (! ReplayGuards::isWellFormedId($item['call_id'] ?? null)) {
                continue;
            }

            $text = $item['arguments'] ?? '';
            $held = is_string($item['call_id'] ?? null)
                ? ToolCallWireIds::storedCallOf($toolCalls, $taken, $item['call_id'], $text, self::callIdOf(...), is_string($item['name'] ?? null) ? $item['name'] : null)
                : null;

            if ($held !== null) {
                $taken[$held] = true;

                continue;
            }

            if (! (new ToolCall('', '', $text))->hasMalformedArguments()) {
                throw PrismException::unreplayableStoredContent();
            }
        }
    }

    /**
     * Whether a result of the turn after $owner, before the next user or
     * assistant message, answers the call by its call_id.
     *
     * @param  list<Message>  $messages
     */
    protected static function isAnsweredAfter(array $messages, AssistantMessage $owner, ToolCall $toolCall): bool
    {
        $after = false;
        $calls = array_values($owner->toolCalls);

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
                if (self::stepResultCallId($toolResult, $calls) === self::callIdOf($toolCall)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Which calls of the message its stored function_call items hold, by
     * call index: read as mapOutputItems() reads them.
     *
     * @param  array<array-key, mixed>  $items
     * @return array<int, true>
     */
    protected static function storedHolding(array $items, AssistantMessage $owner): array
    {
        $toolCalls = array_values($owner->toolCalls);
        $taken = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! OutputItems::isReplayable($item)) {
                continue;
            }
            $item = OutputItems::normalize($item);
            if (($item['type'] ?? null) !== 'function_call') {
                continue;
            }
            if (! is_string($item['call_id'] ?? null)) {
                continue;
            }

            $held = ToolCallWireIds::storedCallOf($toolCalls, $taken, $item['call_id'], $item['arguments'] ?? '', self::callIdOf(...), is_string($item['name'] ?? null) ? $item['name'] : null);

            if ($held !== null) {
                $taken[$held] = true;
            }
        }

        return $taken;
    }

    /**
     * A stored function_call under the call_id of a call of its message,
     * under a tool name no call of that call_id has, records a call the
     * message did not make: refused as stored content, before its arguments
     * are compared with anything. The call_id of a call whose arguments
     * cannot be used is compared with nothing here.
     *
     * @param  array<array-key, mixed>  $items
     * @param  array<string, true>  $unusableIds
     *
     * @throws PrismException `unreplayable_stored_content`
     */
    protected static function refuseStoredCallsUnderAnotherName(array $items, AssistantMessage $owner, array $unusableIds = []): void
    {
        $names = [];

        foreach ($owner->toolCalls as $toolCall) {
            if (! isset($unusableIds[self::callIdOf($toolCall)])) {
                $names[self::callIdOf($toolCall)][$toolCall->name] = true;
            }
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! OutputItems::isReplayable($item)) {
                continue;
            }
            $item = OutputItems::normalize($item);
            if (($item['type'] ?? null) !== 'function_call') {
                continue;
            }
            if (! is_string($item['call_id'] ?? null)) {
                continue;
            }
            if (! isset($names[$item['call_id']])) {
                continue;
            }

            if (! is_string($item['name'] ?? null) || ! isset($names[$item['call_id']][$item['name']])) {
                throw PrismException::unreplayableStoredContent();
            }
        }
    }

    /**
     * A stored function_call that records no call of its message and whose
     * arguments cannot be read has nothing to send in their place: refused as
     * a call with malformed arguments, under a call's call_id or not. A
     * call's own record holds it whatever its arguments, as mapOutputItems()
     * reads it, and is sent.
     *
     * @param  array<array-key, mixed>  $items
     *
     * @throws PrismException `malformed_tool_call_arguments`
     */
    protected static function refuseUnreadableStoredCalls(array $items, AssistantMessage $owner): void
    {
        $toolCalls = array_values($owner->toolCalls);
        $taken = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! OutputItems::isReplayable($item)) {
                continue;
            }
            $item = OutputItems::normalize($item);

            if (($item['type'] ?? null) !== 'function_call') {
                continue;
            }

            $text = $item['arguments'] ?? '';
            $held = is_string($item['call_id'] ?? null)
                ? ToolCallWireIds::storedCallOf($toolCalls, $taken, $item['call_id'], $text, self::callIdOf(...), is_string($item['name'] ?? null) ? $item['name'] : null)
                : null;

            if ($held !== null) {
                $taken[$held] = true;

                continue;
            }

            if ((new ToolCall('', '', $text))->hasMalformedArguments()) {
                throw PrismException::malformedToolCallArguments(is_string($item['name'] ?? null) ? $item['name'] : '', new JsonException('The stored arguments cannot be read.'));
            }
        }
    }

    protected function mapMessage(Message $message): void
    {
        if (! $message instanceof AssistantMessage && ! $message instanceof ToolResultMessage) {
            $this->refuseUnanswered();
        }

        match ($message::class) {
            UserMessage::class => $this->mapUserMessage($message),
            AssistantMessage::class => $this->mapAssistantMessage($message),
            ToolResultMessage::class => $this->mapToolResultMessage($message),
            SystemMessage::class => $this->mapSystemMessage($message),
            default => throw new Exception('Could not map message type '.$message::class),
        };
    }

    protected function mapSystemMessage(SystemMessage $message): void
    {
        $this->mappedMessages[] = [
            'role' => 'system',
            'content' => $message->content,
        ];
    }

    /**
     * A stored function_call no call of its turn holds is a call no result
     * was checked against unless a result of that turn answers it: noted
     * here, and refused (`unreplayable_stored_content`) once every other
     * check has passed, before anything runs or is sent.
     */
    protected function refuseUnanswered(): void
    {
        $this->unanswered = $this->unanswered || $this->unheld !== [];
        $this->unheld = [];
    }

    protected function mapToolResultMessage(ToolResultMessage $message): void
    {
        $this->resultsSince = true;

        // A stored item is answered by call_id only: the result's own, else
        // that of the call it names, else the id it is sent under. One under
        // a call's call_id that holds no call takes no result.
        foreach ($message->toolResults as $toolResult) {
            $callId = $toolResult->toolCallResultId !== null && $toolResult->toolCallResultId !== ''
                ? $toolResult->toolCallResultId
                : ($this->callIds[$toolResult->toolCallId] ?? $toolResult->toolCallId);
            $this->unheld = array_values(array_filter(
                $this->unheld,
                fn (array $item): bool => ! $item[1] || $item[0] !== $callId,
            ));
        }

        ToolCallWireIds::assertResultsAnswer($this->answering, $message->toolResults, $this->answered, self::callIdOf(...), $this->resultCallId(...));

        foreach ($message->toolResults as $toolResult) {
            $output = $toolResult->wireResult();
            if (! is_string($output)) {
                // A coded refusal, not a raw JsonException, when JSON cannot encode it.
                $output = is_array($output) ? ToolOutputMarks::encoded($output) : strval($output);
            }

            $this->mappedMessages[] = [
                'type' => 'function_call_output',
                'call_id' => $this->resultCallId($toolResult),
                'output' => $output,
            ];
        }
    }

    protected function mapUserMessage(UserMessage $message): void
    {
        // Attributes go beside role and content and never over them; the ones
        // that would set either are refused before anything is mapped.
        $this->mappedMessages[] = [
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => $message->text()],
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents()),
            ],
        ] + $message->additionalAttributes;
    }

    /**
     * @param  Image[]  $images
     * @return array<int, mixed>
     */
    protected static function mapImageParts(array $images): array
    {
        return array_map(fn (Image $image): array => (new ImageMapper($image))->toPayload(), $images);
    }

    /**
     * @param  Document[]  $documents
     * @return array<int,mixed>
     */
    protected static function mapDocumentParts(array $documents): array
    {
        return array_map(fn (Document $document): array => (new DocumentMapper($document))->toPayload(), $documents);
    }

    /**
     * A call's call_id: its result id, else its own id. Never sent empty.
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    protected function callId(ToolCall $toolCall): string
    {
        $callId = $toolCall->resultId !== null && $toolCall->resultId !== '' ? $toolCall->resultId : $toolCall->id;
        ToolCallIds::assertSendable($callId);

        if ($callId === '') {
            throw PrismException::coded('invalid_tool_call_id', ToolCallIds::MESSAGE);
        }

        // An empty id is no id: nothing names a call by it.
        if ($toolCall->id === '') {
            return $callId;
        }

        $this->callIdSets[$toolCall->id][$callId] = true;

        return $this->callIds[$toolCall->id] = $callId;
    }

    /**
     * The call_id a result answers, read against its step's calls: its own
     * result id, else the call_id of the step's calls with its id when they
     * agree on one, else its id. An empty id names no call.
     *
     * @param  list<ToolCall>  $calls
     */
    protected static function stepResultCallId(ToolResult $toolResult, array $calls): string
    {
        if ($toolResult->toolCallResultId !== null && $toolResult->toolCallResultId !== '') {
            return $toolResult->toolCallResultId;
        }

        if ($toolResult->toolCallId === '') {
            return '';
        }

        $callIds = array_unique(array_map(
            self::callIdOf(...),
            array_filter($calls, fn (ToolCall $toolCall): bool => $toolCall->id === $toolResult->toolCallId),
        ));

        return count($callIds) === 1 ? reset($callIds) : $toolResult->toolCallId;
    }

    /** A call's call_id as callId() gives it, without recording it. */
    protected static function callIdOf(ToolCall $toolCall): string
    {
        return $toolCall->resultId !== null && $toolCall->resultId !== '' ? $toolCall->resultId : $toolCall->id;
    }

    /**
     * A result's call_id: its own result id, else its call's call_id, else
     * the id of the call it names. Never sent empty.
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    protected function resultCallId(ToolResult $toolResult): string
    {
        $callId = $toolResult->toolCallResultId !== null && $toolResult->toolCallResultId !== ''
            ? $toolResult->toolCallResultId
            : ($toolResult->toolCallId === '' ? '' : ($this->callIds[$toolResult->toolCallId] ?? $toolResult->toolCallId));
        ToolCallIds::assertSendable($callId);

        if ($callId === '') {
            throw PrismException::coded('invalid_tool_call_id', ToolCallIds::MESSAGE);
        }

        // A result that names a call of the request under a call_id that
        // call was never sent with answers nothing that was sent.
        if (isset($this->callIdSets[$toolResult->toolCallId]) && ! isset($this->callIdSets[$toolResult->toolCallId][$callId])) {
            throw PrismException::coded('unresolved_tool_result', ToolCallIds::UNRESOLVED_MESSAGE);
        }

        return $callId;
    }

    protected function mapAssistantMessage(AssistantMessage $message): void
    {
        // A run of assistant messages is answered by the results after it.
        if ($this->resultsSince) {
            $this->refuseUnanswered();
            $this->resultsSince = false;
        }

        // Every call's call_id, whichever path sends it, for its results.
        foreach ($message->toolCalls as $toolCall) {
            $resultId = $toolCall->resultId ?? '';

            if ($toolCall->id !== '' && $resultId !== '') {
                $this->callIds[$toolCall->id] = $resultId;
                $this->callIdSets[$toolCall->id][$resultId] = true;
            }
        }

        // Calls are named and answered in message order, wherever they sit.
        $base = $this->callCount;
        $this->callCount += count($message->toolCalls);

        if ($message->toolCalls !== []) {
            $this->answering = array_values($message->toolCalls);
            $this->answered = [];
        }

        $outputItems = $message->additionalContent['output_items'] ?? null;

        if (is_array($outputItems) && $outputItems !== []) {
            $this->mapOutputItems($outputItems, array_values($message->toolCalls), $base);

            return;
        }

        if ($message->toolCalls !== []) {
            $grouped = collect($message->toolCalls)
                ->groupBy(fn (ToolCall $toolCall): string => $toolCall->reasoningId ?? '');

            foreach ($grouped as $reasoningId => $toolCalls) {
                $first = $toolCalls->first();

                if ($reasoningId !== '' && $first instanceof ToolCall) {
                    ToolCallIds::assertSendable($first->reasoningId);

                    $this->mappedMessages[] = [
                        'type' => 'reasoning',
                        'id' => $first->reasoningId,
                        'summary' => $first->reasoningSummary ?? [],
                    ];
                }

                foreach ($toolCalls as $toolCall) {
                    $this->ranks[count($this->mappedMessages)] = $base + (int) array_search($toolCall, array_values($message->toolCalls), true);
                    $this->mappedMessages[] = $this->functionCallItem($toolCall);
                }
            }
        }

        if ($message->content !== '') {
            $mappedMessage = [
                'role' => 'assistant',
                'content' => [
                    [
                        'type' => 'output_text',
                        'text' => $message->content,
                    ],
                ],
            ];

            if (isset($message->additionalContent['citations'])) {
                $mappedMessage['content'][0]['annotations'] = CitationsMapper::mapToOpenAI($message->additionalContent['citations'][0])['annotations'];
            }

            $this->mappedMessages[] = $mappedMessage;
        }
    }

    /**
     * Stored output items, as stored, then every call of the message they do
     * not hold, after them. A stored function_call holds the call with its
     * call_id and arguments, never by name or position.
     *
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls  the message's calls, whose arguments are already checked
     *
     * @throws PrismException `unreplayable_stored_content`, `invalid_tool_call_id`, `malformed_tool_call_arguments`
     */
    protected function mapOutputItems(array $outputItems, array $toolCalls = [], int $base = 0): void
    {
        ReplayGuards::refuseAmbiguousStoredContent($outputItems);

        $taken = [];
        $unreadable = false;

        foreach ($outputItems as $item) {
            // Read by key whether it is replayed or dropped.
            StoredContentTypes::assertUnambiguousKeys($item);

            if (OutputItems::isReplayable($item)) {
                /** @var array<string, mixed> $item */
                $item = OutputItems::normalize($item);
                ToolCallIds::assertSendableIn($item);

                // The same replay every other path sends for unusable arguments.
                if (($item['type'] ?? null) === 'function_call') {
                    // Sent and answered under its call_id: one that is not
                    // well-formed text can be neither sent nor paired. An item
                    // id that is not a non-empty string is no item id.
                    if (! ReplayGuards::isWellFormedId($item['call_id'] ?? null)) {
                        throw PrismException::invalidToolCallId();
                    }

                    if (array_key_exists('id', $item) && ! ReplayGuards::isWellFormedId($item['id'])) {
                        if (is_string($item['id']) && $item['id'] !== '') {
                            throw PrismException::invalidToolCallId();
                        }

                        unset($item['id']);
                    }

                    $text = $item['arguments'] ?? '';

                    // The call this item records, by call_id and arguments;
                    // arguments that cannot be read, only by the provider's
                    // own record of the call (its name and identical text).
                    $held = is_string($item['call_id'] ?? null)
                        ? ToolCallWireIds::storedCallOf($toolCalls, $taken, $item['call_id'], $text, self::callIdOf(...), is_string($item['name'] ?? null) ? $item['name'] : null)
                        : null;

                    // A held item goes out with its call's own arguments, never
                    // the stored text: what was compared is what is sent.
                    $item['arguments'] = ($held !== null ? $toolCalls[$held] : new ToolCall('', '', $text))->replayableArgumentsText();

                    // Arguments that cannot be read, on an item that records
                    // no call, have nothing to send in their place: refused,
                    // after any call left unheld is. Under a call's own
                    // call_id the item takes no result, so nothing answers
                    // it: refused once every other check has passed.
                    $standsIn = $held === null && (new ToolCall('', '', $text))->hasMalformedArguments();
                    $underCall = in_array($item['call_id'], array_map(self::callIdOf(...), $toolCalls), true);
                    $unreadable = $unreadable || ($standsIn && ! $underCall);
                    $this->standIn = $this->standIn || ($standsIn && $underCall);

                    if ($held === null && ! $standsIn) {
                        $this->unheld[] = [$item['call_id'], ! $underCall];
                    }

                    if ($held !== null) {
                        $taken[$held] = true;
                        $this->ranks[count($this->mappedMessages)] = $base + $held;
                    }
                }

                $this->mappedMessages[] = $item;
            }
        }

        // A call the stored items do not hold is sent after them, and named
        // after them: the stored items keep the provider's ids.
        foreach ($toolCalls as $index => $toolCall) {
            if (! isset($taken[$index])) {
                // Unusable arguments no stored item claims, answered by a
                // result of the turn, are sent empty beside it.
                $empty = $this->emptyArguments->offsetExists($toolCall);

                if (! $empty) {
                    $toolCall->assertUsableArguments();
                }

                $this->mappedMessages[] = $this->functionCallItem($toolCall, $empty);
            }
        }

        if ($unreadable) {
            throw PrismException::unreplayableStoredContent();
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    protected function functionCallItem(ToolCall $toolCall, bool $emptyArguments = false): array
    {
        ToolCallIds::assertSendable($toolCall->id);

        // An empty item id is no item id: the call is paired by its call_id.
        return [
            ...($toolCall->id === '' ? [] : ['id' => $toolCall->id]),
            'call_id' => $this->callId($toolCall),
            'type' => 'function_call',
            'name' => $toolCall->name,
            'arguments' => $emptyArguments ? '{}' : $toolCall->argumentsAsJson(),
        ];
    }
}
