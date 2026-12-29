<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Maps;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

class MessageMap
{
    /**
     * @param  array<int, Message>  $messages
     * @param  SystemMessage[]  $systemPrompts
     */
    public function __construct(
        protected array $messages,
        protected array $systemPrompts
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function __invoke(): array
    {
        return array_merge(...array_map(
            $this->mapMessage(...),
            [...$this->systemPrompts, ...$this->messages]
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function mapMessage(Message $message): array
    {
        return match (true) {
            $message instanceof SystemMessage => [['role' => 'system', 'content' => $message->content]],
            $message instanceof UserMessage => [$this->mapUserMessage($message)],
            $message instanceof AssistantMessage => [$this->mapAssistantMessage($message)],
            $message instanceof ToolResultMessage => array_map(fn (ToolResult $toolResult): array => [
                'role' => 'tool',
                'tool_call_id' => $toolResult->toolCallId,
                'content' => $toolResult->result,
            ], array_values($message->toolResults)),
            default => throw new PrismException('Could not map message type '.$message::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapUserMessage(UserMessage $message): array
    {
        $images = array_map(fn (Image $image): array => (new ImageMapper($image))->toPayload(), $message->images());

        return [
            'role' => 'user',
            // Not every service takes a list of parts, so plain text stays a string.
            'content' => $images === []
                ? $message->text()
                : [['type' => 'text', 'text' => $message->text()], ...array_values($images)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapAssistantMessage(AssistantMessage $message): array
    {
        return [
            'role' => 'assistant',
            'content' => $message->content,
            ...$message->toolCalls === [] ? [] : ['tool_calls' => array_map(fn (ToolCall $toolCall): array => [
                'id' => $toolCall->id,
                'type' => 'function',
                'function' => [
                    'name' => $toolCall->name,
                    'arguments' => json_encode($toolCall->arguments() ?: (object) [], JSON_THROW_ON_ERROR),
                ],
            ], array_values($message->toolCalls))],
        ];
    }
}
