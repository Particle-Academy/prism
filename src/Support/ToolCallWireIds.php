<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Exceptions\PrismException;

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
                    if (is_array($call) && is_string($call['id'] ?? null) && $call['id'] !== '') {
                        $messages[$at]['tool_calls'][$index]['id'] = $state->call($call['id']);
                    }
                }

                continue;
            }

            if (($message['role'] ?? null) !== 'tool') {
                continue;
            }

            if (is_string($message['tool_call_id'] ?? null)) {
                $messages[$at]['tool_call_id'] = $state->result($message['tool_call_id']);
            }

            $content = $message['content'] ?? null;

            foreach (is_array($content) ? $content : [] as $index => $block) {
                if (is_array($block) && is_string($block['tool_call_id'] ?? null)) {
                    $messages[$at]['content'][$index]['tool_call_id'] = $state->result($block['tool_call_id']);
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
     * @param  array<array-key, mixed>  $messages
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function anthropic(array $messages): array
    {
        $state = new ToolCallWireState(self::wireId(...));

        foreach ($messages as $at => $message) {
            $content = is_array($message) ? ($message['content'] ?? null) : null;

            if (! is_array($content)) {
                continue;
            }

            $calls = array_filter($content, fn (mixed $block): bool => is_array($block) && self::isAnthropicCall($block['type'] ?? null) && is_string($block['id'] ?? null) && $block['id'] !== '');

            if ($calls !== []) {
                $state->startMessage();

                foreach ($calls as $index => $block) {
                    $messages[$at]['content'][$index]['id'] = $state->call($block['id']);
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
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     *
     * @throws PrismException with code duplicate_tool_call_id
     */
    public static function responses(array $items): array
    {
        $state = new ToolCallWireState(self::wireId(...));
        $inCalls = false;

        foreach ($items as $at => $item) {
            $type = is_array($item) ? ($item['type'] ?? null) : null;

            if ($type === 'function_call') {
                if (! $inCalls) {
                    $state->startMessage();
                    $inCalls = true;
                }

                $callId = is_string($item['call_id'] ?? null) && $item['call_id'] !== '' ? $item['call_id'] : null;

                if ($callId !== null) {
                    $items[$at]['call_id'] = $state->call($callId);
                }

                if (is_string($item['id'] ?? null) && $item['id'] !== '') {
                    // An item id equal to its call_id stays equal to it.
                    $items[$at]['id'] = $item['id'] === $callId ? $items[$at]['call_id'] : $state->name($item['id']);
                }
            } elseif ($type === 'function_call_output') {
                $inCalls = false;

                if (is_string($item['call_id'] ?? null)) {
                    $items[$at]['call_id'] = $state->result($item['call_id']);
                }
            }
        }

        $state->startMessage();

        return $items;
    }
}
