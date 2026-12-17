<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolDispatch;

trait ConfiguresTools
{
    protected string|ToolChoice|null $toolChoice = null;

    protected ?Closure $toolDispatchHook = null;

    /**
     * Run a check before EVERY tool call this request dispatches.
     *
     * The hook receives a {@see ToolDispatch} and
     * returns null to let the call run, or a string to refuse it: a refused
     * call is not dispatched, and is answered with that string as a failed
     * tool result. If the hook throws, nothing further is dispatched and the
     * exception propagates. Any other return value throws a PrismException and
     * the call is not dispatched.
     *
     * It runs in this process for every dispatch path -- sequential calls,
     * every call of a concurrent group before any child starts, and approved
     * calls on resume -- and never for a call core does not dispatch. Without
     * a hook, dispatch is unchanged.
     *
     * @param  (Closure(ToolDispatch): ?string)|null  $hook
     */
    public function beforeToolDispatch(?Closure $hook): self
    {
        $this->toolDispatchHook = $hook;

        return $this;
    }

    public function withToolChoice(string|ToolChoice|Tool $toolChoice): self
    {
        $this->toolChoice = $toolChoice instanceof Tool
            ? $toolChoice->name()
            : $toolChoice;

        return $this;
    }
}
