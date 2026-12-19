<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\Step as TextStep;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use WeakMap;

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
 *
 * Each copy remembers, by identity only, the message it was made from, so
 * that what a caller reads back holds its own objects
 * (restoreTextOriginals(), restoreStructuredOriginals()).
 */
class ReplayableMessages
{
    /**
     * A copy made here, and the message it was made from.
     *
     * @var WeakMap<Message, Message>|null
     */
    protected static ?WeakMap $originals = null;

    /**
     * The message a copy was made from, through every copy of a copy; the
     * message itself when it is no copy made here.
     */
    public static function originalOf(Message $message): Message
    {
        while (self::$originals instanceof WeakMap && isset(self::$originals[$message])) {
            $message = self::$originals[$message];
        }

        return $message;
    }

    /**
     * What a text handler returned, with the caller's own message objects put
     * back in place of the copies a provider was sent. Identity only: a
     * message the run made, or changed, stays as it is, and a response
     * holding no copy is returned as it is.
     */
    public static function restoreTextOriginals(TextResponse $response): TextResponse
    {
        $changed = false;
        $steps = $response->steps->map(function (TextStep $step) use (&$changed): TextStep {
            $messages = array_map(self::originalOf(...), $step->messages);

            if ($messages === $step->messages) {
                return $step;
            }

            $changed = true;

            return new TextStep($step->text, $step->finishReason, $step->toolCalls, $step->toolResults, $step->providerToolCalls, $step->usage, $step->meta, $messages, $step->systemPrompts, $step->additionalContent, $step->raw, $step->toolApprovalRequests);
        });
        $messages = $response->messages->map(self::originalOf(...));

        if (! $changed && $messages->all() === $response->messages->all()) {
            return $response;
        }

        return new TextResponse($steps, $response->text, $response->finishReason, $response->toolCalls, $response->toolResults, $response->usage, $response->meta, $messages, $response->additionalContent, $response->raw);
    }

    /**
     * The same for a structured handler, whose messages are on its steps.
     */
    public static function restoreStructuredOriginals(StructuredResponse $response): StructuredResponse
    {
        $changed = false;
        $steps = $response->steps->map(function (StructuredStep $step) use (&$changed): StructuredStep {
            $messages = array_map(self::originalOf(...), $step->messages);

            if ($messages === $step->messages) {
                return $step;
            }

            $changed = true;

            return new StructuredStep($step->text, $step->finishReason, $step->usage, $step->meta, $messages, $step->systemPrompts, $step->additionalContent, $step->structured, $step->toolCalls, $step->providerToolCalls, $step->toolResults, $step->raw, $step->toolApprovalRequests);
        });

        return $changed
            ? new StructuredResponse($steps, $response->text, $response->structured, $response->finishReason, $response->usage, $response->meta, $response->toolCalls, $response->providerToolCalls, $response->toolResults, $response->additionalContent, $response->raw)
            : $response;
    }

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
                self::remember($messages[$index], $message);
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
                self::remember($messages[$index], $message);
                // Rebuilt on every read: report its replayed marks as the stored turn's.
                ToolOutputMarks::derivedFrom($messages[$index], $message);
            }
        }

        return $messages;
    }

    protected static function remember(Message $copy, Message $original): void
    {
        if (! self::$originals instanceof WeakMap) {
            /** @var WeakMap<Message, Message> $originals */
            $originals = new WeakMap;
            self::$originals = $originals;
        }

        self::$originals[$copy] = $original;
    }
}
