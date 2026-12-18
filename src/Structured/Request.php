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
use Prism\Prism\Support\CacheMarkLedger;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Support\ReplayGuards;
use Prism\Prism\Support\ToolDispatchHooks;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolDispatch;

class Request implements PrismRequest
{
    use ChecksSelf, HasProviderOptions, HasReasoning;

    /** Every cache mark this call drops, and each tool result as it was read. */
    protected ?CacheMarkLedger $cacheMarkLedger = null;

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
        // Made here, not on first read, so that reading or projecting the
        // request leaves it as it was.
        $this->cacheMarkLedger = new CacheMarkLedger($cacheMarksReport);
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
        ReplayGuards::systemPrompts($this->systemPrompts);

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
        ReplayGuards::conversation($this->messages);

        return ReplayableMessages::of($this->messages, $this->cacheMarkLedger());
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

        // The tool loop records the model's reply before it builds the next
        // request: from here on, drops belong to that later step.
        if ($message instanceof AssistantMessage) {
            $this->cacheMarkLedger()->nextStep();
        }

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
     * Every cache mark this call has dropped so far, in step order: one per
     * mark, each with the step of the request it was dropped from. Complete
     * on every read, and logs nothing.
     *
     * @return list<DroppedCacheMark>
     */
    public function droppedCacheMarks(): array
    {
        // Reading the conversation records its tool output, from the same
        // reads the send uses.
        $this->messages();

        return $this->cacheMarkLedger()->all();
    }

    /**
     * Records marks a provider dropped while building this request's body.
     *
     * @param  list<DroppedCacheMark>  $marks
     */
    public function recordCacheMarks(array $marks): void
    {
        $this->cacheMarkLedger()->record($marks);
    }

    /**
     * Runs $send as this request's call: every request it sends reports
     * what it dropped to the onCacheMarksDropped() hook first.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public function whileSending(Closure $send): mixed
    {
        return $this->cacheMarkLedger()->during($send);
    }

    /** A copy that records and reports nothing: for a payload that is only projected. */
    public function withoutCacheMarksReport(): static
    {
        $copy = clone $this;
        // Shares the reads only of a ledger that exists: projecting must not
        // change the request it projects.
        $copy->cacheMarkLedger = CacheMarkLedger::silent($this->cacheMarkLedger);

        return $copy;
    }

    /** @internal */
    public function cacheMarkLedger(): CacheMarkLedger
    {
        return $this->cacheMarkLedger ??= new CacheMarkLedger($this->cacheMarksReport);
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
