<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The conversation as a provider can be sent it.
 *
 * A tool call whose arguments could not be parsed cannot go back as written,
 * and a provider requires the call beside its result. Once a result answers
 * the call, the error is on record and the call is sent with no arguments. A
 * call nobody answered is left alone, so that mapping it still fails with
 * `malformed_tool_call_arguments`.
 *
 * A result answers a call of the assistant turn it directly follows (only
 * tool results between), as every id-keyed wire pairs them. Ids repeat across
 * turns (a server numbering each turn's calls from `call_0`), so a result in
 * one turn never answers a call of another that shares its id.
 *
 * Tool output is data: every provider, built in or registered, reads the
 * conversation from here, so a cache_control inside a tool result is removed
 * here, on a copy, and reported (ToolOutputMarks). It is read at send time,
 * so changing a message or its output after it was added changes nothing.
 */
class ReplayableMessages
{
    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public static function of(array $messages, ?CacheMarkLedger $ledger = null): array
    {
        foreach ($messages as $index => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            $toolResults = array_map(fn (ToolResult $toolResult): ToolResult => ToolOutputMarks::fromResult($toolResult, $ledger), $message->toolResults);

            if ($toolResults !== $message->toolResults) {
                $messages[$index] = $message->withToolResults($toolResults);
            }
        }

        foreach (ReplayGuards::answeredCallIds($messages) as $index => $answered) {
            $message = $messages[$index];
            if ($answered === []) {
                continue;
            }
            if (! $message instanceof AssistantMessage) {
                continue;
            }

            $toolCalls = array_map(
                fn (ToolCall $toolCall): ToolCall => isset($answered[$toolCall->id])
                    ? $toolCall->withoutMalformedArguments()
                    : $toolCall,
                $message->toolCalls,
            );

            if ($toolCalls !== $message->toolCalls) {
                $messages[$index] = $message->withToolCalls($toolCalls);
                // Rebuilt on every read: report its replayed marks as the stored turn's.
                ToolOutputMarks::derivedFrom($messages[$index], $message);
            }
        }

        return $messages;
    }
}
