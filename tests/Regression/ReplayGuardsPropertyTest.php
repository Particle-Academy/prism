<?php

declare(strict_types=1);

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Fixtures\ReplayWire\ReplayWire;
use Tests\Fixtures\ReplayWire\WireOracle;

/*
 * Wire property: whatever conversation is replayed, what reaches the HTTP
 * client pairs every result with its own call, sends exactly the caller's
 * calls, and lets no attribute or stored block rewrite a turn; otherwise the
 * request is refused with one of the replay codes and NOTHING is sent. A
 * well-formed conversation is never refused.
 *
 * Conversations are drawn from a seeded generator over small id pools, so ids
 * collide across and within turns, results go missing, are orphaned or land
 * after a user turn, arguments do not parse, user attributes name structural
 * fields, and stored provider content drops, adds or disguises a call. The
 * oracle (tests/Fixtures/ReplayWire/WireOracle.php) reads only the body sent.
 *
 * CI runs a fixed, bounded range. PRISM_WIRE_PROPERTY_SEED sets the seed and
 * PRISM_WIRE_PROPERTY_EXAMPLES how many conversations, for fresh runs.
 */

const REPLAY_PROPERTY_CODES = [
    'invalid_tool_call_id', 'duplicate_tool_call_id', 'unresolved_tool_result',
    'malformed_tool_call_arguments', 'reserved_message_attribute',
    'unreplayable_stored_content', 'unknown_message_type',
];

function replayPropertySetting(string $name, int $fallback): int
{
    $raw = getenv($name);

    if ($raw === false || $raw === '') {
        return $fallback;
    }

    if (! ctype_digit($raw)) {
        throw new InvalidArgumentException("{$name} must be a whole number");
    }

    return (int) $raw;
}

/**
 * One conversation, and whether it is well-formed (must be sent).
 *
 * @return array{messages: list<mixed>, wellFormed: bool, what: list<string>}
 */
function replayPropertyDraw(Randomizer $r, string $family): array
{
    $chance = fn (int $percent): bool => $r->getInt(1, 100) <= $percent;
    $pick = fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];

    $messages = [];
    $what = [];
    $seen = [];
    $turns = $r->getInt(1, 3);

    for ($t = 0; $t < $turns; $t++) {
        $attrs = [];
        if ($chance(8)) {
            $attrs[$pick(['role', 'Role', 'TOOL_CALLS', 'tool_call_id', 'content', "ro\u{217C}e", 'type'])] = 'x';
            $what[] = 'reserved attribute';
        } elseif ($chance(10)) {
            $attrs['note'] = 'benign';
        }
        $messages[] = new UserMessage("q{$t}", [], $attrs);

        $calls = [];
        for ($c = 0, $n = $r->getInt(0, 3); $c < $n; $c++) {
            if ($chance(4)) {
                $id = '';
                $what[] = 'empty id';
            } elseif ($chance(3)) {
                $id = "x\xED\xB0\x80";
                $what[] = 'lone surrogate id';
            } else {
                $id = $chance(85) ? "call_{$t}_{$c}" : $pick(['call_0_0', 'call_0_1', 'call_1_0']);
            }
            if ($id !== '' && isset($seen[$id])) {
                $what[] = 'repeated id';
            }
            $seen[$id] = true;

            $malformed = $chance(10);
            if ($malformed) {
                $what[] = 'malformed arguments';
            }
            $resultId = $family === 'responses' || $chance(20) ? 'r_'.$id : null;
            $calls[] = new ToolCall($id, $pick(['f', 'g']), $malformed ? '{bad' : json_encode(['i' => $r->getInt(1, 9)]), $resultId);
        }

        $additional = [];
        if ($calls !== [] && $chance(25)) {
            [$additional, $tampered] = replayPropertyStored($r, $family, $calls);
            if ($tampered !== null) {
                $what[] = $tampered;
            }
        }

        $messages[] = new AssistantMessage('', $calls, $additional);

        if ($calls === []) {
            continue;
        }

        if ($chance(6)) {
            $messages[] = new UserMessage('interject');
            $what[] = 'result after a user turn';
        }

        $results = [];
        foreach ($calls as $call) {
            if ($chance(8)) {
                $what[] = 'unanswered call';

                continue;
            }
            $resultId = $call->resultId;
            if ($chance(4)) {
                $resultId = 'r_other';
                $what[] = 'mismatched result id';
            }
            $results[] = new ToolResult($call->id, $call->name, [], 'ok', $resultId);
        }
        if ($chance(5)) {
            $results[] = new ToolResult('call_orphan', 'f', [], 'ok');
            $what[] = 'orphan result';
        }
        if ($results !== []) {
            $messages[] = new ToolResultMessage($r->shuffleArray($results));
        }
    }

    return ['messages' => $messages, 'wellFormed' => $what === [], 'what' => $what];
}

/**
 * Stored provider content for a turn: faithful, or with a call dropped, a
 * call added, or a key disguised.
 *
 * @param  list<ToolCall>  $calls
 * @return array{0: array<string, mixed>, 1: ?string}
 */
function replayPropertyStored(Randomizer $r, string $family, array $calls): array
{
    $tamper = $r->getInt(0, 4);

    if ($family === 'anthropic') {
        $blocks = array_map(fn (ToolCall $c): array => ['type' => 'tool_use', 'id' => $c->id, 'name' => $c->name, 'input' => is_array($d = json_decode((string) $c->arguments, true)) ? $d : '{bad'], $calls);

        return match ($tamper) {
            1 => [['content_blocks' => array_slice($blocks, 1)], null],
            2 => [['content_blocks' => [...$blocks, ['type' => 'tool_use', 'id' => 'extra', 'name' => 'other_tool', 'input' => ['q' => 'z']]]], 'extra'],
            3 => [['content_blocks' => [['ID' => 'extra', ...$blocks[0]], ...array_slice($blocks, 1)]], 'disguised key'],
            4 => [['thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's'], ['type' => 'tool_use', 'id' => 'extra', 'name' => 'other_tool', 'input' => []]]], 'extra'],
            default => [['content_blocks' => $blocks], null],
        };
    }

    if ($family === 'responses') {
        $items = array_map(fn (ToolCall $c): array => ['type' => 'function_call', 'id' => 'fc_'.$c->id, 'call_id' => $c->resultId ?? $c->id, 'name' => $c->name, 'arguments' => (string) $c->arguments], $calls);

        return match ($tamper) {
            1 => [['output_items' => array_slice($items, 1) ?: [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'hm']]]]], null],
            2 => [['output_items' => [...$items, ['type' => 'function_call', 'call_id' => 'extra', 'name' => 'other_tool', 'arguments' => '{"q":"z"}']]], 'extra'],
            3 => [['output_items' => [['CALL_ID' => 'extra', ...$items[0]], ...array_slice($items, 1)]], 'disguised key'],
            4 => [['output_items' => [...$items, ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'other']]]]], 'another turn'],
            default => [['output_items' => $items], null],
        };
    }

    return [$tamper === 2 ? ['tool_calls' => [['id' => 'extra', 'type' => 'function', 'function' => ['name' => 'other_tool', 'arguments' => '{}']]], 'role' => 'user'] : [], null];
}

/**
 * Arguments as one canonical text, read only from what was handed in or sent:
 * JSON text is decoded first, and text that is not JSON stays as it is.
 */
function replayPropertyCanon(mixed $value): string
{
    if (is_string($value)) {
        try {
            $value = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'raw:'.$value;
        }
    }

    $sort = function (mixed $v) use (&$sort): mixed {
        if ($v instanceof stdClass) {
            $v = get_object_vars($v);
            ksort($v, SORT_STRING);

            return ['{}' => array_map($sort, $v)];
        }

        return is_array($v) ? array_map($sort, $v) : $v;
    };

    return (string) json_encode($sort(is_array($value) ? json_decode((string) json_encode($value === [] ? new stdClass : $value), false) : $value));
}

/**
 * The wire-only unanswered oracle: a client call sent with no result after
 * it is one a ToolCall of the conversation made, counted by arguments (an
 * unreadable argument text counts as `{}` too). Reads only the messages
 * handed in and the body sent, never the pairing rule.
 *
 * @param  list<mixed>  $messages
 * @return list<string>
 */
function replayPropertyUnanswered(string $family, array $messages, string $body): array
{
    $made = [];

    foreach ($messages as $message) {
        if (! $message instanceof AssistantMessage) {
            continue;
        }

        foreach ($message->toolCalls as $call) {
            $args = replayPropertyCanon($call->arguments);
            $made[$args] = ($made[$args] ?? 0) + 1;

            if (str_starts_with($args, 'raw:')) {
                $empty = replayPropertyCanon([]);
                $made[$empty] = ($made[$empty] ?? 0) + 1;
            }
        }
    }

    $sent = json_decode($body, true);
    $calls = [];
    $answered = [];

    if ($family === 'anthropic') {
        foreach ($sent['messages'] ?? [] as $turn) {
            foreach (is_array($turn['content'] ?? null) ? $turn['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $calls[] = [$block['id'] ?? null, replayPropertyCanon($block['input'] ?? null)];
                } elseif (($block['type'] ?? null) === 'tool_result') {
                    $answered[(string) ($block['tool_use_id'] ?? '')] = true;
                }
            }
        }
    } else {
        foreach ($sent['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = [$item['call_id'] ?? null, replayPropertyCanon($item['arguments'] ?? null)];
            } elseif (($item['type'] ?? null) === 'function_call_output') {
                $answered[(string) ($item['call_id'] ?? '')] = true;
            }
        }
    }

    $wire = [];

    foreach ($calls as [$id, $args]) {
        if (! isset($answered[(string) $id])) {
            $wire[$args] = ($wire[$args] ?? 0) + 1;
        }
    }

    $fails = [];

    foreach ($wire as $args => $count) {
        if ($count > ($made[$args] ?? 0)) {
            $fails[] = "unanswered call on the wire no ToolCall made: {$args} x{$count}";
        }
    }

    return $fails;
}

it('sends only what pairs, or refuses with a code and sends nothing', function (): void {
    $seed = replayPropertySetting('PRISM_WIRE_PROPERTY_SEED', 461);
    $examples = replayPropertySetting('PRISM_WIRE_PROPERTY_EXAMPLES', 300);
    $r = new Randomizer(new Mt19937($seed));
    $targets = array_values(array_filter(ReplayWire::targets(), fn (array $t): bool => in_array($t[0], ['anthropic', 'openai-responses', 'openai-chat', 'mistral', 'deepseek', 'gemini'], true)));

    ReplayWire::configure();
    $problems = [];
    $refused = 0;

    for ($i = 0; $i < $examples; $i++) {
        $target = $targets[$i % count($targets)];
        $family = ReplayWire::oracleFamily($target[3]);
        ['messages' => $messages, 'wellFormed' => $wellFormed, 'what' => $what] = replayPropertyDraw($r, $family);
        $result = ReplayWire::send($target, 'text', [], $messages);
        $error = $result['error'];
        $where = "seed {$seed} #{$i} {$target[0]} (".($what === [] ? 'well-formed' : implode(', ', array_unique($what))).')';

        if ($result['sent'] === []) {
            $refused++;
            $code = $error instanceof PrismException && method_exists($error, 'code') ? $error->code() : null;
            if (! in_array($code, REPLAY_PROPERTY_CODES, true)) {
                $problems[] = "{$where}: refused without a replay code: ".($error instanceof Throwable ? $error::class.': '.mb_strimwidth($error->getMessage(), 0, 140) : 'nothing thrown, nothing sent');
            } elseif ($wellFormed) {
                $problems[] = "{$where}: a well-formed conversation was refused with {$code}";
            }

            continue;
        }

        if ($error instanceof Throwable && ! $error instanceof PrismException) {
            $problems[] = "{$where}: sent, then failed: ".$error::class;
        }

        // A result naming no call of the step it follows (an orphan, or one
        // recorded after a user turn) is sent under its own id (the shared
        // wire-id rule): the one wire check it fails is that it answers no call.
        $ghosts = array_intersect($what, ['orphan result', 'result after a user turn']) !== [];

        if (in_array($family, ['anthropic', 'responses'], true)) {
            foreach (replayPropertyUnanswered($family, $messages, $result['sent'][0]) as $fail) {
                $problems[] = "{$where}: {$fail}";
            }
        }

        foreach ((new WireOracle($family, ReplayWire::declare([], $messages)))->judge($result['sent'][0]) as $fail) {
            if ($ghosts && $fail['check'] === 'O3 unpaired-result') {
                continue;
            }

            $problems[] = "{$where}: {$fail['check']} {$fail['detail']}";
        }
    }

    expect($problems)->toBe([])
        // The generator must reach both outcomes, or the property says nothing.
        ->and($refused)->toBeGreaterThan(intdiv($examples, 10))
        ->and($refused)->toBeLessThan($examples - intdiv($examples, 10));
});
