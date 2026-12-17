<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Replicate\Maps;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

class MessageMap
{
    /**
     * Map Prism messages to Replicate prompt format.
     *
     * @param  array<int, Message>  $messages
     */
    public static function map(array $messages): string
    {
        $prompt = '';

        foreach ($messages as $message) {
            $prompt .= match ($message::class) {
                SystemMessage::class => self::mapSystemMessage($message),
                UserMessage::class => self::mapUserMessage($message),
                AssistantMessage::class => self::mapAssistantMessage($message),
                ToolResultMessage::class => self::mapToolResultMessage($message),
                default => '',
            };
        }

        return trim($prompt);
    }

    /**
     * The request's system prompts as Replicate's `system_prompt` input, one
     * paragraph each, or null when there are none. Text, structured and
     * stream send it the same way.
     *
     * @param  array<int, SystemMessage>  $systemPrompts
     */
    public static function systemPrompt(array $systemPrompts): ?string
    {
        if ($systemPrompts === []) {
            return null;
        }

        return implode("\n\n", array_map(fn (SystemMessage $prompt): string => $prompt->content, $systemPrompts));
    }

    protected static function mapSystemMessage(SystemMessage $message): string
    {
        return "System: {$message->content}\n\n";
    }

    protected static function mapUserMessage(UserMessage $message): string
    {
        return "User: {$message->text()}\n\n";
    }

    protected static function mapAssistantMessage(AssistantMessage $message): string
    {
        return "Assistant: {$message->content}\n\n";
    }

    protected static function mapToolResultMessage(ToolResultMessage $message): string
    {
        $results = [];

        foreach ($message->toolResults as $result) {
            // Output JSON cannot encode is refused, not sent as an empty result.
            $wire = $result->wireResult();
            $resultText = is_string($wire) ? $wire : ToolOutputMarks::encoded($wire);

            $results[] = sprintf(
                'Tool: %s\nResult: %s',
                $result->toolName,
                $resultText
            );
        }

        return "Tool Results:\n".implode("\n\n", $results)."\n\n";
    }
}
