<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

use Exception;
use JsonSerializable;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\StreamFailureUsage;
use Prism\Prism\ValueObjects\ToolCall;
use Throwable;

class PrismException extends Exception implements JsonSerializable
{
    private ?StreamFailureUsage $streamFailureUsage = null;

    public ?int $httpStatus = null;

    public ?string $responseBody = null;

    private ?string $errorCode = null;

    private ?string $toolName = null;

    /**
     * A stable, cross-language name for why the request was refused, shared
     * with prism-ts and prism-py (e.g. `cache_breakpoint_conflict`). Null for
     * an exception that has not been given one. The same value as code().
     */
    public function errorCode(): ?string
    {
        return $this->code();
    }

    /**
     * The tool name a refusal is about, for logs only: chosen by the model
     * or the application, so never part of the message.
     */
    public function toolName(): ?string
    {
        return $this->toolName;
    }

    public function withToolName(?string $name): static
    {
        $this->toolName = $name;

        return $this;
    }

    public function withErrorCode(?string $code): static
    {
        $this->errorCode = $code;

        return $this;
    }

    public static function coded(string $code, string $message): self
    {
        if ($code === PrismStoredContentRefused::CODE) {
            return new PrismStoredContentRefused($message);
        }

        return (new self($message))->withErrorCode($code);
    }

    public function streamFailureUsage(): ?StreamFailureUsage
    {
        return $this->streamFailureUsage;
    }

    public function withStreamFailureUsage(?StreamFailureUsage $usage): static
    {
        $this->streamFailureUsage = $usage;

        return $this;
    }

    /**
     * Preserve the existing public JSON fields; never expose Exception internals.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $public = [];
        foreach ((array) $this as $key => $value) {
            if (! str_contains((string) $key, "\0")) {
                $public[$key] = $value;
            }
        }

        return [
            ...$public,
            ...($this->streamFailureUsage instanceof StreamFailureUsage ? ['failure_usage' => $this->streamFailureUsage->toArray()] : []),
            ...($this->errorCode !== null ? ['error_code' => $this->errorCode] : []),
        ];
    }

    public static function promptOrMessages(): self
    {
        return new self('You can only use `prompt` or `messages`');
    }

    /**
     * Fixed text: the name was chosen by the model, so it is kept for logs
     * (toolName()) and never written into text a model can be sent.
     */
    public static function toolNotFound(string $name, Throwable $previous): self
    {
        return (new self('The tool this call names is not one of the tools offered.', previous: $previous))
            ->withErrorCode('tool_not_found')
            ->withToolName($name);
    }

    public static function multipleToolsFound(string $name, Throwable $previous): self
    {
        return new self(
            sprintf('Multiple tools with the name %s found', $name),
            previous: $previous
        );
    }

    public static function toolCallFailed(ToolCall $toolCall, Throwable $previous): self
    {
        return new self(
            sprintf('Calling %s tool failed', $toolCall->name),
            previous: $previous
        );
    }

    /** Fixed text, as toolNotFound(): the name is kept in toolName(). */
    public static function malformedToolCallArguments(string $toolName, Throwable $previous): self
    {
        return (new self('The arguments of this tool call are not valid JSON.', previous: $previous))
            ->withErrorCode('malformed_tool_call_arguments')
            ->withToolName($toolName);
    }

    /**
     * Something other than a message this request can send, where only such
     * a message may be: anything but a system message among the system
     * prompts, or a message the provider has no way to carry.
     */
    public static function unknownMessageType(string $what): self
    {
        return (new self(sprintf('Cannot send %s.', $what)))->withErrorCode('unknown_message_type');
    }

    /** Names no id. One text for the code on every path, shared with the ports. */
    public static function invalidToolCallId(): self
    {
        return (new self(ToolCallIds::MESSAGE))->withErrorCode('invalid_tool_call_id');
    }

    /** Names no id, argument or content. */
    public static function duplicateToolCallId(): self
    {
        return (new self(
            'Two tool calls or two tool results in this request would be sent with the same id, '
            .'so they could not be told apart.'
        ))->withErrorCode('duplicate_tool_call_id');
    }

    public static function unresolvedToolResult(): self
    {
        return (new self(
            'A tool result in this request does not name exactly one tool call of the turn it '
            .'answers, so it could not be sent under that call.'
        ))->withErrorCode('unresolved_tool_result');
    }

    /** Names no field or value. */
    public static function reservedMessageAttribute(): self
    {
        return (new self(
            "A user message's additional attributes may not set its role, content, type or "
            .'tool-call fields, or use a key holding a control character, a bidirectional control or a line or paragraph separator.'
        ))->withErrorCode('reserved_message_attribute');
    }

    public static function unreplayableStoredContent(): self
    {
        return new PrismStoredContentRefused;
    }

    /**
     * The stable code of a refusal, or null: the same string the TypeScript
     * and Python ports carry (`invalid_tool_call_id`, ...). A METHOD, as on
     * `PrismUrlRefused` and `PrismRunException`, which narrow it to a string:
     * `Exception::$code` is an int. See prism-parity
     * `docs/decisions/0004-error-codes.md`.
     */
    public function code(): ?string
    {
        return $this->errorCode;
    }

    /** Fixed text, as toolNotFound(): the name is kept in toolName(). */
    public static function toolCallArgumentsNotAnObject(string $toolName): self
    {
        return (new self('The arguments of this tool call are not a JSON object.'))
            ->withErrorCode('malformed_tool_call_arguments')
            ->withToolName($toolName);
    }

    public static function toolCallArgumentsNotDeclared(string $toolName): self
    {
        return (new self('The arguments of this tool call cannot be used: they name a parameter the tool does not declare.'))
            ->withToolName($toolName);
    }

    public static function toolApprovalExpired(string $toolName): self
    {
        return new self(sprintf('Not run: the approval for tool %s was recorded by an earlier version and has expired. Call the tool again if it is still needed, and the person will be asked to approve it again.', $toolName));
    }

    public static function invalidParameterInTool(string $toolName, Throwable $previous): self
    {
        return new self(
            sprintf('Invalid parameters for tool : %s', $toolName),
            previous: $previous
        );
    }

    public static function invalidReturnTypeInTool(string $toolName, Throwable $previous): self
    {
        return new self(
            sprintf('Invalid return type for tool : %s. Tools must return string.', $toolName),
            previous: $previous
        );
    }

    public static function providerResponseError(
        string $message,
        ?int $httpStatus = null,
        ?string $responseBody = null,
    ): self {
        $e = new self($message);
        $e->httpStatus = $httpStatus;
        $e->responseBody = $responseBody;

        return $e;
    }

    public static function providerRequestError(string $model, Throwable $previous): self
    {
        return new self(vsprintf('Sending to model (%s) failed: %s', [
            $model,
            $previous->getMessage(),
        ]), previous: $previous);
    }

    public static function providerRequestErrorWithDetails(
        string $provider,
        int $statusCode,
        ?string $errorType,
        ?string $errorMessage,
        ?Throwable $previous = null
    ): self {
        $message = sprintf(
            '%s Error [%d]: %s%s',
            $provider,
            $statusCode,
            $errorType !== null ? "{$errorType} - " : '',
            $errorMessage ?? 'Unknown error'
        );

        return new self($message, $statusCode, $previous);
    }

    public static function unsupportedProviderAction(string $method, string $provider): self
    {
        return new self(sprintf(
            '%s is not supported by %s',
            ucfirst($method),
            $provider,
        ));
    }
}
