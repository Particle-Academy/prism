<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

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
 * a call that ran first can have its result recorded after another's. Each
 * result is placed at the step's only call with its id, or, where that id
 * repeats, at the only such call with the result's tool name. Arguments
 * never decide an order. When any result cannot be placed that way (no name
 * where its id repeats, a name several of those calls share, no call of the
 * step, or a call another result took), the order given is kept, and a step
 * whose call ids are all distinct is never reordered. A result never moves
 * to another message.
 */
class StepResultOrder
{
    /**
     * @param  ToolCall[]  $toolCalls  the step's calls
     * @param  ToolResult[]  $toolResults  results answering them, as recorded
     * @return ToolResult[]
     */
    public static function inCallOrder(array $toolCalls, array $toolResults): array
    {
        $calls = array_values($toolCalls);
        $results = array_values($toolResults);
        $ids = array_map(fn (ToolCall $toolCall): string => $toolCall->id, $calls);

        if (count($ids) === count(array_unique($ids))) {
            return $toolResults;
        }

        $placed = [];
        $taken = [];

        foreach ($results as $at => $result) {
            $candidates = array_keys(array_filter($calls, fn (ToolCall $toolCall): bool => $toolCall->id === $result->toolCallId));

            if (count($candidates) > 1) {
                $candidates = $result->toolName === ''
                    ? []
                    : array_values(array_filter($candidates, fn (int $index): bool => $calls[$index]->name === $result->toolName));
            }

            if (count($candidates) !== 1 || isset($taken[$candidates[0]])) {
                return $toolResults;
            }

            $taken[$candidates[0]] = true;
            $placed[$at] = $candidates[0];
        }

        asort($placed);

        return array_map(fn (int $at): ToolResult => $results[$at], array_keys($placed));
    }

    /**
     * Each tool result message, its results in the order of the calls of the
     * assistant message with calls before it. A message whose order does not
     * change is returned as it is. Results then answer those calls in order,
     * and one whose name or arguments differ from its call's, where the call
     * id repeats, is refused (ToolCallWireIds::assertResultsAnswer()).
     *
     * @param  array<int, Message>  $messages
     * @return array<int, Message>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function messages(array $messages): array
    {
        $calls = [];
        $answered = [];

        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $calls = $message->toolCalls;
                $answered = [];

                continue;
            }

            if (! $message instanceof ToolResultMessage || $calls === []) {
                continue;
            }

            $ordered = self::inCallOrder($calls, $message->toolResults);
            ToolCallWireIds::assertResultsAnswer($calls, $ordered, $answered);

            if (array_values($ordered) !== array_values($message->toolResults)) {
                $messages[$index] = $message->withToolResults(array_values($ordered));
            }
        }

        return $messages;
    }
}
