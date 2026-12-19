<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Maps;

use Exception;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;

class MessageMap
{
    /** @var array<int, mixed> */
    protected array $mappedMessages = [];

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
            $output = $toolResult->result;
            if (! is_string($output)) {
                $output = is_array($output) ? json_encode(
                    $output,
                    JSON_THROW_ON_ERROR,
                ) : strval($output);
            }

            $this->mappedMessages[] = [
                'type' => 'function_call_output',
                'call_id' => $toolResult->toolCallResultId,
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

    protected function mapAssistantMessage(AssistantMessage $message): void
    {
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
                    $this->mappedMessages[] = [
                        'type' => 'reasoning',
                        'id' => $first->reasoningId,
                        'summary' => $first->reasoningSummary ?? [],
                    ];
                }

                foreach ($toolCalls as $toolCall) {
                    $this->mappedMessages[] = [
                        'id' => $toolCall->id,
                        'call_id' => $toolCall->resultId,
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
        $held = self::pairFunctionCalls($outputItems, $toolCalls);

        foreach ($outputItems as $key => $item) {
            if (OutputItems::isReplayable($item)) {
                /** @var array<string, mixed> $item */
                $item = OutputItems::normalize($item);

                // The arguments go out as the call's own, the same replay every
                // other path sends (unusable arguments as none), never as the
                // stored text: what was compared is what is sent.
                if (isset($held[$key])) {
                    $item['arguments'] = $held[$key]->replayableArgumentsText();
                }

                $this->mappedMessages[] = $item;
            }
        }
    }

    /**
     * The stored items are sent in place of the turn's calls, so each stored
     * function_call must BE one of those calls: the call's call_id, tool name
     * and arguments (as they would be sent), with no two items claiming one
     * call. Results pair by call_id, so an item sharing only an item id holds
     * no call. (The item id itself is the provider's reference and may arrive
     * after the call was named, so it is not compared.) A stored message item
     * is the assistant's own, and says so. Anything else would tell the
     * provider something about the turn that is not what it was, and the
     * request is refused.
     *
     * @param  array<array-key, mixed>  $outputItems
     * @param  array<array-key, ToolCall>  $toolCalls
     * @return array<array-key, ToolCall> per stored function_call (by its key), the call it holds
     *
     * @throws PrismStoredContentRefused
     */
    protected static function pairFunctionCalls(array $outputItems, array $toolCalls): array
    {
        // One call_id, one call: a turn whose calls share one cannot say which
        // of them a stored function_call is.
        $callIds = array_map(fn (ToolCall $toolCall): string => $toolCall->resultId ?? $toolCall->id, $toolCalls);

        if (count($callIds) !== count(array_unique($callIds))) {
            throw new PrismStoredContentRefused;
        }

        $unclaimed = array_map(
            fn (ToolCall $toolCall): array => [$toolCall, ReplayGuards::canonical(ReplayGuards::callArguments($toolCall))],
            $toolCalls,
        );
        $pairs = [];

        foreach ($outputItems as $itemKey => $item) {
            if (! OutputItems::isReplayable($item)) {
                continue;
            }

            /** @var array<string, mixed> $item */
            if ($item['type'] === 'message' && ($item['role'] ?? null) !== 'assistant') {
                throw new PrismStoredContentRefused;
            }

            if ($item['type'] !== 'function_call') {
                continue;
            }

            $arguments = ReplayGuards::canonical(ReplayGuards::callArguments(
                new ToolCall('', '', ToolCall::storableArguments($item['arguments'] ?? ''))
            ));
            $held = null;

            foreach ($unclaimed as $key => [$toolCall, $callArguments]) {
                if (($item['call_id'] ?? null) === ($toolCall->resultId ?? $toolCall->id)
                    && ($item['name'] ?? null) === $toolCall->name
                    && $arguments === $callArguments) {
                    $held = $key;

                    break;
                }
            }

            if ($held === null) {
                throw new PrismStoredContentRefused;
            }

            $pairs[$itemKey] = $unclaimed[$held][0];
            unset($unclaimed[$held]);
        }

        return $pairs;
    }
}
