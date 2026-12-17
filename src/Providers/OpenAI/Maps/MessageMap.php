<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Exception;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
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

class MessageMap
{
    /** @var array<int, mixed> */
    protected array $mappedMessages = [];

    /** @var array<string, string> each call's call_id, by the call's id */
    protected array $callIds = [];

    /**
     * @param  array<int, Message>  $messages
     * @param  SystemMessage[]  $systemPrompts
     */
    public function __construct(
        protected array $messages,
        protected array $systemPrompts
    ) {
        $this->messages = array_merge(
            $this->systemPrompts,
            $this->messages
        );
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

        $this->mappedMessages = ToolCallWireIds::responses($this->mappedMessages);
        ToolCallIds::refuseDuplicatesInItems($this->mappedMessages);

        return $this->mappedMessages;
    }

    protected function mapMessage(Message $message): void
    {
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

    protected function mapToolResultMessage(ToolResultMessage $message): void
    {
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
        $this->mappedMessages[] = [
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => $message->text()],
                ...self::mapImageParts($message->images()),
                ...self::mapDocumentParts($message->documents()),
            ],
            ...$message->additionalAttributes,
        ];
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

        return $this->callIds[$toolCall->id] = $callId;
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
            : ($this->callIds[$toolResult->toolCallId] ?? $toolResult->toolCallId);
        ToolCallIds::assertSendable($callId);

        if ($callId === '') {
            throw PrismException::coded('invalid_tool_call_id', ToolCallIds::MESSAGE);
        }

        return $callId;
    }

    protected function mapAssistantMessage(AssistantMessage $message): void
    {
        // Every call's call_id, whichever path sends it, for its results.
        foreach ($message->toolCalls as $toolCall) {
            $resultId = $toolCall->resultId ?? '';

            if ($toolCall->id !== '' && $resultId !== '') {
                $this->callIds[$toolCall->id] = $resultId;
            }
        }

        $outputItems = $message->additionalContent['output_items'] ?? null;

        if (is_array($outputItems) && $outputItems !== []) {
            $this->mapOutputItems($outputItems, $message->toolCalls);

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
                    ToolCallIds::assertSendable($toolCall->id);

                    $this->mappedMessages[] = [
                        'id' => $toolCall->id,
                        'call_id' => $this->callId($toolCall),
                        'type' => 'function_call',
                        'name' => $toolCall->name,
                        'arguments' => $toolCall->argumentsAsJson(),
                    ];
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
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls  the message's calls, whose arguments are already checked
     */
    protected function mapOutputItems(array $outputItems, array $toolCalls = []): void
    {
        foreach ($outputItems as $item) {
            // Read by key whether it is replayed or dropped.
            StoredContentTypes::assertUnambiguousKeys($item);

            if (OutputItems::isReplayable($item)) {
                /** @var array<string, mixed> $item */
                $item = OutputItems::normalize($item);
                ToolCallIds::assertSendableIn($item);

                // The same replay every other path sends for unusable arguments.
                if (($item['type'] ?? null) === 'function_call') {
                    $text = $item['arguments'] ?? '';
                    $call = collect($toolCalls)->first(fn (ToolCall $toolCall): bool => $toolCall->arguments === $text)
                        ?? new ToolCall('', '', $text);
                    $item['arguments'] = $call->replayableArgumentsText();
                }

                $this->mappedMessages[] = $item;
            }
        }
    }
}
