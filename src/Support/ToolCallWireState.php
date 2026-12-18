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

    /**
     * The message's wire ids, per kind of call (`client`, or `server` for an
     * Anthropic server or MCP call) and original id, in order. A result
     * answers only a call of its own kind.
     *
     * @var array<string, array<string, list<string>>>
     */
    protected array $calls = [];

    /** @var array<string, array<string, list<?int>>> each call's place in message order, beside; null where unknown */
    protected array $ranks = [];

    /** @var array<string, array<string, int>> how many results named each original id so far, per kind */
    protected array $answered = [];

    /** @var array<string, array<string, string>> the latest wire id each original call id was sent under, per kind */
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
        foreach ($this->calls as $kind => $calls) {
            foreach ($calls as $id => $wires) {
                $answered = $this->answered[$kind][$id] ?? 0;

                // Some but not all of several same-id calls answered: which ones is unknown.
                if ($answered > 0 && $answered < count($wires)) {
                    throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
                }
            }
        }

        $this->calls = [];
        $this->ranks = [];
        $this->answered = [];
    }

    /** A call's wire id, recorded for the results of its kind that answer it. */
    public function call(string $id, string $kind = 'client', ?int $rank = null): string
    {
        $wire = $this->name($id);
        $this->calls[$kind][$id][] = $wire;
        $this->ranks[$kind][$id][] = $rank;
        $this->latest[$kind][$id] = $wire;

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
     * A result's wire id: the wire id of the next unanswered client call it
     * names in the message it answers, or its own id when that message has
     * no call with it.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public function result(string $id): string
    {
        if (! isset($this->calls['client'][$id])) {
            // It names no call of its message. Sent as it is, unless an
            // earlier row already sent that id, or a call of another kind in
            // its message has it: then it could answer either.
            if (isset($this->used[$id]) || isset($this->calls['server'][$id])) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }

            $this->used[$id] = true;

            return $id;
        }

        return $this->answer('client', $id);
    }

    /**
     * A server tool result's wire id (Anthropic `*_tool_result`). It answers
     * only a server or MCP call: the next unanswered one with its id in the
     * message holding it. A paused turn can carry it on in a later assistant
     * message, where it takes the wire id its server call was last sent
     * under. One that only a client call's id could name is refused.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public function serverResult(string $id): string
    {
        if (isset($this->calls['server'][$id])) {
            return $this->answer('server', $id);
        }

        if (isset($this->calls['client'][$id]) || (! isset($this->latest['server'][$id]) && isset($this->latest['client'][$id]))) {
            throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
        }

        $wire = $this->latest['server'][$id] ?? $id;
        $this->used[$wire] = true;

        return $wire;
    }

    /**
     * The wire id of the next unanswered call of $kind with $id.
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected function answer(string $kind, string $id): string
    {
        $k = $this->answered[$kind][$id] ?? 0;

        if ($k >= count($this->calls[$kind][$id])) {
            throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
        }

        $this->answered[$kind][$id] = $k + 1;
        $wires = $this->calls[$kind][$id];
        $ranks = $this->ranks[$kind][$id] ?? [];

        // In message order where every call's place is known: a call sent
        // after the stored ones can come first in the message.
        if (count($ranks) === count($wires) && ! in_array(null, $ranks, true)) {
            array_multisort($ranks, SORT_NUMERIC, $wires);
        }

        return $wires[$k];
    }
}
