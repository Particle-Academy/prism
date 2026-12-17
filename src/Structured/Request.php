<?php

declare(strict_types=1);

namespace Prism\Prism\Structured;

use Closure;
use Prism\Prism\Concerns\ChecksSelf;
use Prism\Prism\Concerns\HasProviderOptions;
use Prism\Prism\Concerns\HasReasoning;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\StructuredMode;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Support\ToolDispatchHooks;
use Prism\Prism\Support\ToolOutputMarks;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolDispatch;

class Request implements PrismRequest
{
    use ChecksSelf, HasProviderOptions, HasReasoning;

    /**
     * @param  SystemMessage[]  $systemPrompts
     * @param  array<int, Message>  $messages
     * @param  array<int, Tool>  $tools
     * @param  array<string, mixed>  $clientOptions
     * @param  array{0: array<int, int>|int, 1?: Closure|int, 2?: ?callable, 3?: bool}  $clientRetry
     * @param  array<string, mixed>  $providerOptions
     * @param  array<int, ProviderTool>  $providerTools
     */
    public function __construct(
        protected array $systemPrompts,
        protected string $model,
        protected string $providerKey,
        protected ?string $prompt,
        protected array $messages,
        protected ?int $maxTokens,
        protected int|float|null $temperature,
        protected int|float|null $topP,
        protected ?int $topK,
        protected array $clientOptions,
        protected array $clientRetry,
        protected Schema $schema,
        protected StructuredMode $mode,
        protected array $tools,
        protected string|ToolChoice|null $toolChoice,
        protected int $maxSteps,
        array $providerOptions = [],
        protected array $providerTools = [],
        ?bool $reasoningEnabled = null,
        protected ?Closure $toolDispatchHook = null,
        protected ?Closure $cacheMarksReport = null,
    ) {
        // The deprecated tools-array form of CallsTools finds the hook through the tools.
        ToolDispatchHooks::register($this, $tools);
        $this->providerOptions = $providerOptions;
        $this->reasoningEnabled = $reasoningEnabled;
    }

    /**
     * A clone skips the constructor, so it registers here: a hooked clone must
     * stay visible to the deprecated tools-array form even once the original
     * is gone. (A hook is a Closure, so a hooked request cannot be serialised.)
     */
    public function __clone()
    {
        ToolDispatchHooks::register($this, $this->tools);
    }

    /**
     * @return SystemMessage[]
     */
    public function systemPrompts(): array
    {
        return $this->systemPrompts;
    }

    #[\Override]
    public function model(): string
    {
        return $this->model;
    }

    public function provider(): string
    {
        return $this->providerKey;
    }

    public function prompt(): ?string
    {
        return $this->prompt;
    }

    /**
     * @return array<int, Message>
     */
    public function messages(): array
    {
        return ReplayableMessages::of($this->messages);
    }

    public function maxTokens(): ?int
    {
        return $this->maxTokens;
    }

    public function temperature(): int|float|null
    {
        return $this->temperature;
    }

    public function topP(): int|float|null
    {
        return $this->topP;
    }

    public function topK(): ?int
    {
        return $this->topK;
    }

    /**
     * @return array<string, mixed>
     */
    public function clientOptions(): array
    {
        return $this->clientOptions;
    }

    /**
     * @return array{0: array<int, int>|int, 1?: Closure|int, 2?: ?callable, 3?: bool}
     */
    public function clientRetry(): array
    {
        return $this->clientRetry;
    }

    public function schema(): Schema
    {
        return $this->schema;
    }

    public function mode(): StructuredMode
    {
        return $this->mode;
    }

    public function addMessage(Message $message): self
    {
        $this->messages = array_merge($this->messages, [$message]);

        return $this;
    }

    /**
     * @param  Message[]  $messages
     */
    public function setMessages(array $messages): self
    {
        $this->messages = $messages;

        return $this;
    }

    /**
     * The send's report of dropped cache marks, if one was set.
     *
     * @return (Closure(list<DroppedCacheMark>): void)|null
     */
    public function cacheMarksReport(): ?Closure
    {
        return $this->cacheMarksReport;
    }

    /**
     * The marks this request's tool output drops, one per mark. Complete on
     * every read; reading them reports and logs nothing.
     *
     * @return list<DroppedCacheMark>
     */
    public function droppedCacheMarks(): array
    {
        return ToolOutputMarks::droppedIn($this->messages);
    }

    /**
     * Hands $dropped to the send's report, when one is set and something was
     * dropped.
     *
     * @param  list<DroppedCacheMark>  $dropped
     */
    public function reportCacheMarks(array $dropped): void
    {
        if ($this->cacheMarksReport instanceof Closure && $dropped !== []) {
            ($this->cacheMarksReport)($dropped);
        }
    }

    /** A copy that reports nothing: for a payload that is only projected. */
    public function withoutCacheMarksReport(): static
    {
        $copy = clone $this;
        $copy->cacheMarksReport = null;

        return $copy;
    }

    /**
     * The check run before every tool dispatch, if one was set.
     *
     * @return (Closure(ToolDispatch): ?string)|null
     */
    public function toolDispatchHook(): ?Closure
    {
        return $this->toolDispatchHook;
    }

    /**
     * @return array<int, Tool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    public function toolChoice(): string|ToolChoice|null
    {
        return $this->toolChoice;
    }

    public function maxSteps(): int
    {
        return $this->maxSteps;
    }

    /**
     * @return array<int, ProviderTool>
     */
    public function providerTools(): array
    {
        return $this->providerTools;
    }

    public function resetToolChoice(): self
    {
        if (is_string($this->toolChoice) || $this->toolChoice === ToolChoice::Any) {
            $this->toolChoice = ToolChoice::Auto;
        }

        return $this;
    }
}
