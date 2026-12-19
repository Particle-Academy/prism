<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The ids tool calls and results are sent with, one rule for every map that
 * carries them.
 *
 * Some providers number calls per response ("0", "1", ...), a host can record
 * a call again under its id, and a model can repeat an id inside one
 * response, so a conversation can hold one id more than once. A request is
 * walked oldest first with a USED set of every id it sends. The first use of
 * an id keeps it, byte for byte. A later call whose id is already used gets
 * the first wireId() candidate not in USED. Results pair with the calls of
 * the assistant message they answer, IN ORDER per id: the first result
 * naming an id takes the first such call's wire id, the second the second.
 *
 * Ids already unique pass through unchanged, a body already remapped passes
 * through byte-identical, and a wire id depends only on earlier rows, so a
 * request's prefix is the same in the next request. Nothing stored changes:
 * this is the wire only.
 *
 * Pairing is refused, with `duplicate_tool_call_id`, only where it is
 * ambiguous: more results name an id than the message has calls with it, or
 * some but not all of several same-id calls are answered.
 */
class ToolCallWireIds
{
    /**
     * A reused id's candidate for n = 1, 2, ...: `<id>_<n>` when the id is
     * [A-Za-z0-9_-] and the result is at most 64 characters, otherwise
     * `<p>_<h>`, where p is the id with every other character deleted, cut to
     * 47 ("id" if nothing is left), and h the first 16 lowercase hex digits
     * of SHA-256(id, a line feed, n). Pinned by the cross-language corpus.
     */
    public static function wireId(string $id, int $n): string
    {
        $plain = $id.'_'.$n;

        if (preg_match('/\A[A-Za-z0-9_-]+\z/D', $id) === 1 && strlen($plain) <= 64) {
            return $plain;
        }

        $prefix = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $id), 0, 47);

        return ($prefix === '' ? 'id' : $prefix).'_'.substr(hash('sha256', $id."\n".$n), 0, 16);
    }

    /**
     * Mistral accepts only nine letters and digits as an id, so its reused
     * id's candidate is nine characters derived from the same inputs: each of
     * the first nine bytes of SHA-256(id, a line feed, n), modulo 62, indexes
     * 0-9a-zA-Z. A candidate already in USED bumps n, as for wireId().
     */
    public static function mistralWireId(string $id, int $n): string
    {
        $digits = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $hash = hash('sha256', $id."\n".$n, true);
        $wire = '';

        for ($i = 0; $i < 9; $i++) {
            $wire .= $digits[ord($hash[$i]) % 62];
        }

        return $wire;
    }

    /**
     * Chat Completions messages: an assistant message's `tool_calls[].id`,
     * and a `tool` message's `tool_call_id` (on the message, or on each entry
     * of its content where a provider sends results that way).
     *
     * @param  array<array-key, mixed>  $messages
     * @param  (Closure(string, int): string)|null  $form  the provider's candidate form; wireId() by default
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function chat(array $messages, ?Closure $form = null): array
    {
        $state = new ToolCallWireState($form ?? self::wireId(...));

        foreach ($messages as $at => $message) {
            if (! is_array($message)) {
                continue;
            }

            $toolCalls = $message['tool_calls'] ?? null;

            if (is_array($toolCalls) && $toolCalls !== []) {
                $state->startMessage();

                foreach ($toolCalls as $index => $call) {
                    if (is_array($call) && is_string($call['id'] ?? null)) {
                        $messages[$at]['tool_calls'][$index]['id'] = $state->call(self::present($call['id']));
                    }
                }

                continue;
            }

            if (($message['role'] ?? null) !== 'tool') {
                continue;
            }

            if (is_string($message['tool_call_id'] ?? null)) {
                $messages[$at]['tool_call_id'] = $state->result(self::present($message['tool_call_id']));
            }

            $content = $message['content'] ?? null;

            foreach (is_array($content) ? $content : [] as $index => $block) {
                if (is_array($block) && is_string($block['tool_call_id'] ?? null)) {
                    $messages[$at]['content'][$index]['tool_call_id'] = $state->result(self::present($block['tool_call_id']));
                }
            }
        }

        $state->startMessage();

        return $messages;
    }

    /**
     * Anthropic messages: an assistant message's `tool_use` blocks and server
     * tool calls (`server_tool_use`, `mcp_tool_use`, any `*_tool_use`), and
     * the `tool_result` / `*_tool_result` blocks that answer them, whether
     * built from the request's calls or replayed from stored content. A
     * server tool's result in the same assistant message pairs there.
     *
     * $ranks gives, by `<message>.<block>` path, the place of a call's
     * ToolCall in its message. Those calls are named and paired in that
     * order (see inMessageOrder()); the blocks stay where they are.
     *
     * @param  array<array-key, mixed>  $messages
     * @param  array<string, int>  $ranks
     * @param  array<string, true>  $appended  paths of blocks appended after the stored ones
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function anthropic(array $messages, array $ranks = [], array $appended = []): array
    {
        $state = new ToolCallWireState(self::wireId(...));

        foreach ($messages as $at => $message) {
            $content = is_array($message) ? ($message['content'] ?? null) : null;

            if (! is_array($content)) {
                continue;
            }

            foreach ($content as $block) {
                if (! is_array($block)) {
                    continue;
                }

                // An empty id is no id: a call or result without one as text
                // pairs with nothing, client or server. A result answers a
                // call by its tool_use_id.
                if ((self::isAnthropicCall($block['type'] ?? null) && (! is_string($block['id'] ?? null) || $block['id'] === ''))
                    || (self::isAnthropicResult($block['type'] ?? null) && (! is_string($block['tool_use_id'] ?? null) || $block['tool_use_id'] === ''))) {
                    throw PrismException::coded('invalid_tool_call_id', ToolCallIds::MESSAGE);
                }
            }

            $calls = array_filter($content, fn (mixed $block): bool => is_array($block) && self::isAnthropicCall($block['type'] ?? null) && is_string($block['id'] ?? null) && $block['id'] !== '');

            if ($calls !== []) {
                $state->startMessage();

                // Named in message order with appended blocks after the
                // stored ones; answered in message order, appended included.
                $order = self::inMessageOrder(array_keys($calls), fn (int|string $index): ?int => isset($appended[$at.'.'.$index]) ? null : ($ranks[$at.'.'.$index] ?? null));

                foreach ($order as $index) {
                    $messages[$at]['content'][$index]['id'] = $state->call($calls[$index]['id'], $calls[$index]['type'] === 'tool_use' ? 'client' : 'server', $ranks[$at.'.'.$index] ?? null);
                }
            }

            foreach ($content as $index => $block) {
                if (is_array($block) && self::isAnthropicResult($block['type'] ?? null) && is_string($block['tool_use_id'] ?? null)) {
                    $messages[$at]['content'][$index]['tool_use_id'] = $block['type'] === 'tool_result'
                        ? $state->result($block['tool_use_id'])
                        : $state->serverResult($block['tool_use_id']);
                }
            }
        }

        $state->startMessage();

        return $messages;
    }

    /** Whether an Anthropic block of $type is a call: `tool_use` or `*_tool_use`. */
    public static function isAnthropicCall(mixed $type): bool
    {
        return $type === 'tool_use' || (is_string($type) && str_ends_with($type, '_tool_use'));
    }

    /** Whether an Anthropic block of $type is a result: `tool_result` or `*_tool_result`. */
    public static function isAnthropicResult(mixed $type): bool
    {
        return $type === 'tool_result' || (is_string($type) && str_ends_with($type, '_tool_result'));
    }

    /**
     * OpenAI Responses items. One assistant message's calls are a run of
     * `function_call` items not broken by a `function_call_output`. A call's
     * `call_id` is remapped and its results follow it. Its item id (optional
     * on input) is renamed separately by the same rule, which keeps the `fc_`
     * prefix, since both forms keep the start of the id. An item id equal to
     * its `call_id` is sent equal to the call's wire id instead.
     *
     * $ranks gives, by item index, the place of a call's ToolCall in the
     * request's messages. A turn's calls are named and paired in that order
     * (see inMessageOrder()); the items stay where they are.
     *
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, int>  $ranks
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function responses(array $items, array $ranks = []): array
    {
        $state = new ToolCallWireState(self::wireId(...));
        $turn = [];

        foreach ($items as $at => $item) {
            $type = is_array($item) ? ($item['type'] ?? null) : null;

            if ($type === 'function_call') {
                $turn[] = $at;
            } elseif ($type === 'function_call_output') {
                $items = self::nameTurn($items, $turn, $state, $ranks);
                $turn = [];

                if (is_string($item['call_id'] ?? null)) {
                    $items[$at]['call_id'] = $state->result($item['call_id']);
                }
            }
        }

        $items = self::nameTurn($items, $turn, $state, $ranks);
        $state->startMessage();

        return $items;
    }

    /**
     * $positions (wire order) in the order their calls are named: a call with
     * a rank (its ToolCall's place in message order) takes the next ranked
     * slot in rank order; a call with none (a stored item or block no
     * ToolCall holds) keeps its own slot. With no ranks, or ranks already in
     * wire order, this is wire order.
     *
     * @param  list<int|string>  $positions
     * @param  Closure(int|string): ?int  $rank
     * @return list<int|string>
     */
    public static function inMessageOrder(array $positions, Closure $rank): array
    {
        $ranked = array_values(array_filter($positions, fn (int|string $at): bool => $rank($at) !== null));
        usort($ranked, fn (int|string $a, int|string $b): int => $rank($a) <=> $rank($b));

        $order = [];

        foreach ($positions as $at) {
            $order[] = $rank($at) === null ? $at : (array_shift($ranked) ?? $at);
        }

        return $order;
    }

    /**
     * Which of $toolCalls (not yet in $taken) a stored call block or item
     * records: the first with its id, its tool name (when the block or item
     * names one) and the same arguments, never by name or position alone.
     * Null when none does.
     *
     * Arguments that cannot be read are not arguments. A call holding them is
     * recorded only by the provider's own record of it: a block or item with
     * its id, its stored tool name and the identical raw arguments (as a call
     * made with them would hold them). An empty
     * placeholder never stands in for them, and a block or item whose own
     * arguments cannot be read records no other call. A block holding no
     * arguments at all records the first usable call with its id.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<int, true>  $taken
     */
    public static function storedCallOf(array $toolCalls, array $taken, string $id, mixed $arguments, ?Closure $idOf = null, ?string $name = null): ?int
    {
        $idOf ??= fn (ToolCall $toolCall): string => $toolCall->id;
        $raw = null;
        $unreadable = false;

        if (is_object($arguments)) {
            // An object as stored (an empty one, say) reads as its JSON text.
            $arguments = json_encode($arguments) ?: '[null]';
        }

        // The text `[]` is how an empty argument set was once stored: as a
        // record of a call it stands for none, and the call's own are sent.
        if (is_string($arguments) && trim($arguments, " \t\n\r") === '[]') {
            $arguments = '{}';
        }

        if ($arguments !== null) {
            // Read as a call's would be: text with none at all is an empty
            // object, and a value is kept as a call made with it keeps it.
            $probe = new ToolCall('', '', $arguments);
            $raw = ToolCall::storableArguments($arguments);
            $unreadable = $probe->hasMalformedArguments();
            $arguments = $unreadable ? null : $probe->arguments();
        }

        $wanted = $arguments === null ? null : self::canonicalArguments($arguments);

        if (! $unreadable && $arguments !== null && $wanted === null) {
            return null;
        }

        foreach ($toolCalls as $index => $toolCall) {
            if (isset($taken[$index])) {
                continue;
            }
            if ($idOf($toolCall) !== $id) {
                continue;
            }
            // Under another tool's name it records a call the turn did not make.
            if ($name !== null && $name !== $toolCall->name) {
                continue;
            }

            if ($toolCall->hadMalformedArguments()) {
                // Only the provider's own record: same name, same raw text.
                if ($unreadable && $name !== null && $name === $toolCall->name && self::sameReceived($raw, $toolCall->receivedArguments())) {
                    return $index;
                }

                continue;
            }

            if ($unreadable) {
                continue;
            }

            if ($wanted === null || $wanted === self::canonicalArguments($toolCall->arguments())) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Refuses results that do not plainly answer the calls they pair with.
     * Results pair in message order, the k-th result naming an id with the
     * k-th call holding it; where a message holds an id more than once, a
     * result whose tool name or arguments differ from its call's is
     * ambiguous. A result without a name or arguments contradicts nothing.
     *
     * @param  array<int, ToolCall>  $toolCalls  the calls of the message the results answer
     * @param  array<int, ToolResult>  $toolResults
     * @param  array<array-key, int>  $answered  how many results named each id so far; updated
     * @param  array<array-key, true>  $repeated  ids that repeat anywhere in the request: a result under one is compared with its call wherever it is
     *
     * @param-out array<array-key, int> $answered
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function assertResultsAnswer(array $toolCalls, array $toolResults, array &$answered, ?Closure $idOfCall = null, ?Closure $idOfResult = null, array $repeated = []): void
    {
        $idOfCall ??= fn (ToolCall $toolCall): string => $toolCall->id;
        $idOfResult ??= fn (ToolResult $toolResult): string => $toolResult->toolCallId;
        $byId = [];

        foreach ($toolCalls as $toolCall) {
            $byId[$idOfCall($toolCall)][] = $toolCall;
        }

        foreach ($toolResults as $toolResult) {
            $id = $idOfResult($toolResult);
            $calls = $byId[$id] ?? [];
            $k = $answered[$id] ?? 0;
            $answered[$id] = $k + 1;
            // Only a call takes a result: a stored entry under a call's id
            // that holds no call answers nothing, so a result beyond the
            // calls of that id is one too many.
            if ($calls !== [] && ! isset($calls[$k])) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }
            // A lone call reached only by its call_id (the result's own id
            // names it not) is answered under its own tool name. Its
            // arguments are never compared.
            if (count($calls) === 1 && $toolResult->toolCallId !== $calls[0]->id
                && $toolResult->toolName !== '' && $toolResult->toolName !== $calls[0]->name) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }
            if (count($calls) < 2 && ! isset($repeated[$id])) {
                continue;
            }
            if (! isset($calls[$k])) {
                continue;
            }

            $call = $calls[$k];
            // Only arguments that are a mapping make a claim: none, {} or a
            // list state nothing to compare.
            // Declared as a mapping, but a list can still be passed in.
            /** @var array<mixed> $given */
            $given = $toolResult->args;
            $args = self::canonicalArguments(array_is_list($given) ? null : $given);

            // Found by an id several calls of the step share, a result naming
            // another of them by its own id contradicts the call it lands on.
            // Wherever the id repeats, its name and arguments are compared.
            if ((count($calls) > 1 && $toolResult->toolCallId !== '' && $toolResult->toolCallId !== $call->id)
                || ($toolResult->toolName !== '' && $toolResult->toolName !== $call->name)
                || ($args !== null && $args !== self::canonicalArguments($call->hasMalformedArguments() ? null : $call->arguments()))) {
                throw PrismException::coded('duplicate_tool_call_id', ToolCallIds::DUPLICATE_MESSAGE);
            }
        }
    }

    /**
     * $id, refused when empty: an empty id is no id.
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    protected static function present(string $id): string
    {
        if ($id === '') {
            throw PrismException::coded('invalid_tool_call_id', ToolCallIds::MESSAGE);
        }

        return $id;
    }

    /**
     * One Responses turn's calls, named in message order.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<int|string>  $turn  the turn's call items, in wire order
     * @param  array<array-key, int>  $ranks
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    protected static function nameTurn(array $items, array $turn, ToolCallWireState $state, array $ranks): array
    {
        if ($turn === []) {
            return $items;
        }

        $state->startMessage();

        foreach (self::inMessageOrder($turn, fn (int|string $at): ?int => $ranks[$at] ?? null) as $at) {
            /** @var array<string, mixed> $item */
            $item = $items[$at];
            $callId = is_string($item['call_id'] ?? null) && $item['call_id'] !== '' ? $item['call_id'] : null;

            if ($callId !== null) {
                $items[$at]['call_id'] = $state->call($callId);
            }

            if (is_string($item['id'] ?? null) && $item['id'] !== '') {
                // An item id equal to its call_id stays equal to it.
                $items[$at]['id'] = $item['id'] === $callId ? $items[$at]['call_id'] : $state->name($item['id']);
            }
        }

        return $items;
    }

    /**
     * Whether two records hold the same received arguments: identical text
     * where both hold text; where one holds the value its text decoded to
     * (as a call made from streamed text does), the same value.
     */
    protected static function sameReceived(mixed $a, mixed $b): bool
    {
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }

        return self::receivedForm($a) === self::receivedForm($b);
    }

    /**
     * Arguments as a value: text decoded the way a streamed call decodes it,
     * text that is not JSON kept as itself.
     */
    protected static function receivedForm(mixed $arguments): mixed
    {
        if (! is_string($arguments)) {
            return ['value', $arguments];
        }

        try {
            return ['value', json_decode($arguments, true, 512, JSON_THROW_ON_ERROR)];
        } catch (\JsonException) {
            return ['text', $arguments];
        }
    }

    /** Arguments as one JSON text, keys sorted at every level; null for none. */
    protected static function canonicalArguments(mixed $arguments): ?string
    {
        if (is_string($arguments)) {
            try {
                $arguments = Json::decode($arguments, preservingContainerTypes: true);
            } catch (\JsonException) {
                return null;
            }
        }

        if ($arguments === null) {
            return null;
        }

        // An empty container is the same whether it was held as a list or an
        // object: decoders differ on it, so it claims nothing either way.
        $sort = function (mixed $value) use (&$sort): mixed {
            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if ($value === []) {
                return new \stdClass;
            }

            // A whole number is one number however it was written (10.0,
            // 1e2, -0.0): within 2^53 each such float is exactly one integer.
            if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 9007199254740992.0) {
                return (int) $value;
            }

            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        try {
            return json_encode($sort($arguments), JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
