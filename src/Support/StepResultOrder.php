<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * A step's results in the order of its calls.
 *
 * Results that share a call id answer their calls in order, so a step that
 * repeats an id has its results put in call order before ids are assigned:
 * a call that ran first can have its result recorded after another's. A
 * result goes to the step's only call with its id, or, where that id
 * repeats, to the calls with that id and the result's tool name, which the
 * results naming them fill in the order they were recorded. Arguments never
 * decide an order. When any result cannot be placed that way (no name where
 * its id repeats, no call of the step with its id, or more results than
 * calls for its id and name), the order given is kept, and a step whose
 * call ids are all distinct is never reordered. Each message keeps its
 * number of results.
 */
class StepResultOrder
{
    /**
     * @param  ToolCall[]  $toolCalls  the step's calls
     * @param  ToolResult[]  $toolResults  results answering them, as recorded
     * @param  (Closure(ToolCall): string)|null  $idOfCall  the id a call is answered by; its id when null
     * @param  (Closure(ToolResult): string)|null  $idOfResult  the id a result answers; its tool call id when null
     * @return ToolResult[]
     */
    public static function inCallOrder(array $toolCalls, array $toolResults, ?Closure $idOfCall = null, ?Closure $idOfResult = null): array
    {
        $idOfCall ??= fn (ToolCall $toolCall): string => $toolCall->id;
        $idOfResult ??= fn (ToolResult $toolResult): string => $toolResult->toolCallId;
        $calls = array_values($toolCalls);
        $results = array_values($toolResults);
        $ids = array_map($idOfCall, $calls);

        if (count($ids) === count(array_unique($ids))) {
            return $toolResults;
        }

        $placed = [];
        $filled = [];

        foreach ($results as $at => $result) {
            $id = $idOfResult($result);
            $candidates = array_keys(array_filter($ids, fn (string $callId): bool => $callId === $id));

            $repeats = count($candidates) > 1;

            if ($repeats) {
                $candidates = $result->toolName === ''
                    ? []
                    : array_values(array_filter($candidates, fn (int $index): bool => $calls[$index]->name === $result->toolName));
            }

            $group = $id."\0".($repeats ? $result->toolName : '');
            $next = $filled[$group] ?? 0;

            if (! isset($candidates[$next])) {
                return $toolResults;
            }

            $filled[$group] = $next + 1;
            $placed[$at] = $candidates[$next];
        }

        asort($placed);

        return array_map(fn (int $at): ToolResult => $results[$at], array_keys($placed));
    }

    /**
     * Each step's results in the order of its calls. A step is an assistant
     * message with calls and every tool result message after it, up to the
     * next assistant message with calls: its results are placed together,
     * across all of those messages, then given back to the messages in the
     * places they held, each message keeping its number of results. A
     * message whose results do not change is returned as it is. Results then
     * answer those calls in order, and one whose name or arguments differ
     * from its call's, where the call id repeats, is refused
     * (ToolCallWireIds::assertResultsAnswer()).
     *
     * A provider that answers a call by another id than its own (OpenAI
     * Responses, by call_id) gives that id for a call, and, from the step's
     * calls, for a result.
     *
     * @param  array<int, Message>  $messages
     * @param  (Closure(ToolCall): string)|null  $idOfCall
     * @param  (Closure(ToolResult, list<ToolCall>): string)|null  $idOfResult
     * @return array<int, Message>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function messages(array $messages, ?Closure $idOfCall = null, ?Closure $idOfResult = null): array
    {
        // An empty id is no id, wherever it is: refused over the whole
        // request before any step is paired. Only a provider that answers a
        // call by another id (Responses, by call_id) names a call or result
        // by that id when its own is empty.
        if (! $idOfCall instanceof Closure) {
            self::refuseEmptyIds($messages);
        }

        // An id that repeats anywhere in the request leaves every result
        // under it compared with the call it pairs with.
        $repeated = [];
        $seen = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                // A stored entry that holds no call counts too.
                foreach ([...$message->toolCalls, ...self::storedEntries($message, $idOfCall)] as $toolCall) {
                    $id = $idOfCall instanceof Closure ? $idOfCall($toolCall) : $toolCall->id;

                    if (isset($seen[$id])) {
                        $repeated[$id] = true;
                    }

                    $seen[$id] = true;
                }
            }
        }

        if ($repeated !== []) {
            self::assertStoredEntriesAnswered($messages, $idOfCall, $idOfResult, $repeated);
        }

        /** @var list<array{calls: ToolCall[], answers: list<int>}> $steps */
        $steps = [];

        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[] = ['calls' => $message->toolCalls, 'answers' => []];

                continue;
            }

            if ($message instanceof ToolResultMessage && $steps !== []) {
                $last = array_key_last($steps);
                $steps[$last] = ['calls' => $steps[$last]['calls'], 'answers' => [...$steps[$last]['answers'], $index]];
            }
        }

        foreach ($steps as $step) {
            /** @var list<ToolResult> $recorded */
            $recorded = [];

            foreach ($step['answers'] as $index) {
                /** @var ToolResultMessage $message */
                $message = $messages[$index];
                array_push($recorded, ...array_values($message->toolResults));
            }

            $stepCalls = array_values($step['calls']);
            $ofResult = $idOfResult instanceof Closure ? fn (ToolResult $toolResult): string => $idOfResult($toolResult, $stepCalls) : null;
            $ordered = array_values(self::inCallOrder($step['calls'], $recorded, $idOfCall, $ofResult));
            $answered = [];
            $offset = 0;

            foreach ($step['answers'] as $index) {
                /** @var ToolResultMessage $message */
                $message = $messages[$index];
                $count = count($message->toolResults);
                $placed = array_slice($ordered, $offset, $count);
                $offset += $count;

                ToolCallWireIds::assertResultsAnswer($step['calls'], $placed, $answered, $idOfCall, $ofResult, $repeated);

                if ($placed !== array_values($message->toolResults)) {
                    $messages[$index] = $message->withToolResults($placed);
                }
            }
        }

        return $messages;
    }

    /**
     * Refuses a step whose results do not answer its calls one for one: for
     * an id the step calls k times with r results naming it, 0 < r < k or
     * r > k, with `duplicate_tool_call_id`. A step is an assistant message
     * with calls and every tool result message after it, up to the next
     * assistant message with calls. For providers that send no wire ids of
     * their own (ToolCallWireIds applies the same count rule to the others).
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function assertCounts(array $messages): void
    {
        /** @var array<string, int>|null $calls */
        $calls = null;
        $results = [];

        $check = function (?array $calls, array $results): void {
            foreach ($results as $id => $count) {
                if (isset($calls[$id]) && $count !== $calls[$id]) {
                    throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
                }
            }
        };

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $check($calls, $results);
                $calls = array_count_values(array_map(fn (ToolCall $toolCall): string => $toolCall->id, $message->toolCalls));
                $results = [];

                continue;
            }

            if ($message instanceof ToolResultMessage && $calls !== null) {
                foreach ($message->toolResults as $toolResult) {
                    $results[$toolResult->toolCallId] = ($results[$toolResult->toolCallId] ?? 0) + 1;
                }
            }
        }

        $check($calls, $results);
    }

    /**
     * The stored client calls of a message (Anthropic `tool_use` blocks,
     * Responses `function_call` items) under an id no call of the message
     * has: entries that hold no call, as calls of their stored name and
     * arguments.
     *
     * @param  (Closure(ToolCall): string)|null  $idOfCall
     * @return list<ToolCall>
     */
    protected static function storedEntries(AssistantMessage $message, ?Closure $idOfCall): array
    {
        $callIds = array_map(fn (ToolCall $toolCall): string => $idOfCall instanceof Closure ? $idOfCall($toolCall) : $toolCall->id, $message->toolCalls);
        $entries = [];

        foreach (['content_blocks' => ['tool_use', 'id', 'input'], 'output_items' => ['function_call', 'call_id', 'arguments']] as $key => [$type, $idKey, $argumentsKey]) {
            $stored = $message->additionalContent[$key] ?? null;

            if (! is_array($stored)) {
                continue;
            }

            foreach ($stored as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                if (($entry['type'] ?? null) !== $type) {
                    continue;
                }
                $id = $entry[$idKey] ?? null;
                if (! is_string($id)) {
                    continue;
                }
                if ($id === '') {
                    continue;
                }
                if (in_array($id, $callIds, true)) {
                    continue;
                }

                $arguments = $entry[$argumentsKey] ?? null;
                $arguments = is_string($arguments) ? $arguments : (json_encode($arguments) ?: '');
                $entries[] = new ToolCall($id, is_string($entry['name'] ?? null) ? $entry['name'] : '', $arguments, $idOfCall instanceof Closure ? $id : null);
            }
        }

        return $entries;
    }

    /**
     * Where an id repeats in the request, a result a stored entry holding no
     * call takes is compared with that entry's stored name and arguments.
     *
     * @param  array<int, Message>  $messages
     * @param  (Closure(ToolCall): string)|null  $idOfCall
     * @param  (Closure(ToolResult, list<ToolCall>): string)|null  $idOfResult
     * @param  array<array-key, true>  $repeated
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected static function assertStoredEntriesAnswered(array $messages, ?Closure $idOfCall, ?Closure $idOfResult, array $repeated): void
    {
        $entries = [];
        $results = [];
        $ids = [];
        $ofResult = null;

        foreach ([...$messages, null] as $message) {
            if ($message === null || $message instanceof AssistantMessage) {
                if ($entries !== []) {
                    $answered = [];
                    ToolCallWireIds::assertResultsAnswer($entries, $results, $answered, $idOfCall, $ofResult, $repeated);
                }

                if (! $message instanceof AssistantMessage) {
                    continue;
                }

                $entries = array_values(array_filter(
                    self::storedEntries($message, $idOfCall),
                    fn (ToolCall $entry): bool => isset($repeated[$idOfCall instanceof Closure ? $idOfCall($entry) : $entry->id]),
                ));
                $ids = array_map(fn (ToolCall $entry): string => $idOfCall instanceof Closure ? $idOfCall($entry) : $entry->id, $entries);
                $ofResult = $idOfResult instanceof Closure ? fn (ToolResult $toolResult): string => $idOfResult($toolResult, $entries) : null;
                $results = [];

                continue;
            }

            if ($message instanceof ToolResultMessage && $entries !== []) {
                foreach ($message->toolResults as $toolResult) {
                    if (in_array($ofResult instanceof Closure ? $ofResult($toolResult) : $toolResult->toolCallId, $ids, true)) {
                        $results[] = $toolResult;
                    }
                }
            }
        }
    }

    /**
     * Refuses a call or result whose own id is empty, with
     * `invalid_tool_call_id`, on a provider that answers a call by its id.
     *
     * @param  array<int, Message>  $messages
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    protected static function refuseEmptyIds(array $messages): void
    {
        foreach ($messages as $message) {
            $ids = match (true) {
                $message instanceof AssistantMessage => array_map(fn (ToolCall $toolCall): string => $toolCall->id, $message->toolCalls),
                $message instanceof ToolResultMessage => array_map(fn (ToolResult $toolResult): string => $toolResult->toolCallId, $message->toolResults),
                default => [],
            };

            if (in_array('', $ids, true)) {
                throw PrismException::invalidToolCallId();
            }
        }
    }
}
