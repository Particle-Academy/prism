<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Exceptions\PrismException;

/**
 * One request's walk for ToolCallWireIds: the USED set, and the calls of the
 * assistant message the results that follow answer.
 */
class ToolCallWireState
{
    /** @var array<string, true> every id the request sends so far */
    protected array $used = [];

    /** @var array<string, list<string>> the message's wire ids, per original id, in order */
    protected array $calls = [];

    /** @var array<string, int> how many results named each original id so far */
    protected array $answered = [];

    /** @var array<string, string> the latest wire id each original call id was sent under */
    protected array $latest = [];

    /** @param Closure(string, int): string $form */
    public function __construct(protected Closure $form) {}

    /**
     * A new assistant message's calls begin; the last one's pairing is
     * checked first.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public function startMessage(): void
    {
        foreach ($this->calls as $id => $wires) {
            $answered = $this->answered[$id] ?? 0;

            // Some but not all of several same-id calls answered: which ones is unknown.
            if ($answered > 0 && $answered < count($wires)) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }
        }

        $this->calls = [];
        $this->answered = [];
    }

    /** A call's wire id, recorded for the results that answer it. */
    public function call(string $id): string
    {
        $wire = $this->name($id);
        $this->calls[$id][] = $wire;
        $this->latest[$id] = $wire;

        return $wire;
    }

    /** An id the request sends: kept when unused, otherwise the first free candidate. */
    public function name(string $id): string
    {
        $wire = $id;

        if (isset($this->used[$wire])) {
            $n = 1;

            while (isset($this->used[$wire = ($this->form)($id, $n)])) {
                $n++;
            }
        }

        $this->used[$wire] = true;

        return $wire;
    }

    /**
     * A result's wire id: the wire id of the next unanswered call it names in
     * the message it answers, or its own id when that message has no such
     * call.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public function result(string $id): string
    {
        if (! isset($this->calls[$id])) {
            // It names no call of its message. Sent as it is, unless an
            // earlier row already sent that id: then it could answer either.
            if (isset($this->used[$id])) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }

            $this->used[$id] = true;

            return $id;
        }

        $k = $this->answered[$id] ?? 0;

        if ($k >= count($this->calls[$id])) {
            throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
        }

        $this->answered[$id] = $k + 1;

        return $this->calls[$id][$k];
    }

    /**
     * A server tool result's wire id (Anthropic `*_tool_result`). It pairs
     * like any result in the message holding its call; a paused turn can
     * carry it on in a later assistant message, where it takes the wire id
     * its call was last sent under.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public function serverResult(string $id): string
    {
        if (isset($this->calls[$id])) {
            return $this->result($id);
        }

        $wire = $this->latest[$id] ?? $id;
        $this->used[$wire] = true;

        return $wire;
    }
}
