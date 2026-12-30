<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;

/*
 * Property: a call of a reply runs only when the reply arrived up to the place
 * where it asks for its calls to run, and says so with the words its provider
 * has for that. Otherwise nothing runs, nobody is asked for an approval, and a
 * broken-off stream is never reported as a whole reply.
 *
 * The oracle knows the reply it wrote, byte by byte, and looks only at the tool
 * that ran, the approvals the app sees and the requests that went out. The
 * words that ask for a call are written down here and not read from the source.
 *
 * `openai` is the Responses API; `openai chat` is Chat Completions.
 *
 * Env: PRISM_PROPERTY_EXAMPLES (examples per provider, default small),
 * PRISM_PROPERTY_BASE_SEED (base seed, default fixed), PRISM_PROPERTY_SEED
 * (replay exactly one seed), PRISM_PROPERTY_EVERY_BYTE=1 (break each stream off
 * at every byte and not at a sample; three streams per provider then, one for
 * Azure), PRISM_PROPERTY_ONLY and PRISM_PROPERTY_WITHOUT (one provider: only it,
 * or all but it), PRISM_PROPERTY_PART (2/3: the second of three equal parts of
 * the examples, the same ones in each run with one base seed). A failure prints
 * the seed and the case.
 */

/** What a reply of each provider ends with when its calls are to run. */
const EARLY_END_ASKS = [
    'anthropic' => ['tool_use'],
    'azure' => ['tool_calls', 'stop'],
    'deepseek' => ['tool_calls', 'stop'],
    'gemini' => ['STOP'],
    'groq' => ['tool_calls', 'stop'],
    'mistral' => ['tool_calls', 'stop'],
    'ollama' => ['stop'],
    'openai' => ['completed'],
    'openai chat' => ['tool_calls', 'stop'],
    'openrouter' => ['tool_calls', 'stop'],
    'qwen' => ['tool_calls', 'stop'],
    'requesty' => ['tool_calls', 'stop'],
    'vertex' => ['STOP'],
    'xai' => ['tool_calls', 'stop'],
    'z' => ['tool_calls', 'stop'],
];

/** Words with which some provider ends a reply, beside those above. */
const EARLY_END_WORDS = [
    'length', 'max_tokens', 'MAX_TOKENS', 'model_length', 'CONTINUATION', 'model_context_window_exceeded', 'content_filter', 'sensitive', 'refusal', 'SAFETY',
    'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'MALFORMED_FUNCTION_CALL', 'UNEXPECTED_TOOL_CALL', 'LANGUAGE', 'OTHER', 'FINISH_REASON_UNSPECIFIED',
    'error', 'network_error', 'pause_turn', 'end_turn', 'stop_sequence', 'function_call', 'tool_use', 'tool_calls', 'stop', 'STOP', 'COMPLETE', 'completed', 'null', 'none', 'load', 'unload',
];

/** Stands for a reply without the field. */
const EARLY_END_LEFT_OUT = '~left out~';

function earlyEndInt(string $name, int $default): int
{
    $value = getenv($name);

    return $value !== false && preg_match('/\A\d{1,9}\z/', $value) === 1 ? (int) $value : $default;
}

/** @return list<int> */
function earlyEndSeeds(string $provider, int $examples): array
{
    if (getenv('PRISM_PROPERTY_SEED') !== false) {
        return [earlyEndInt('PRISM_PROPERTY_SEED', 0)];
    }

    // The Azure client waits about 1.5 seconds at the end of each stream, so it gets fewer examples in an ordinary run.
    // The nightly run has a job of its own for it, without this limit.
    $number = max(1, earlyEndInt('PRISM_PROPERTY_EXAMPLES', $examples));
    $number = $provider === 'azure' && getenv('PRISM_PROPERTY_EVERY_BYTE') !== '1' ? min($number, 60) : $number;
    $base = earlyEndInt('PRISM_PROPERTY_BASE_SEED', 157) + crc32($provider);

    return array_map(fn (int $i): int => ($base + $i * 7919) & 0x7FFFFFFF, range(0, $number - 1));
}

/**
 * The part of these examples that PRISM_PROPERTY_PART names, or all of them.
 *
 * @param  array<int, int>  $examples
 * @return list<int>
 */
function earlyEndPart(array $examples): array
{
    $part = getenv('PRISM_PROPERTY_PART') ?: '1/1';

    if (preg_match('/\A([1-9])\/([1-9])\z/', $part, $of) !== 1 || $of[1] > $of[2]) {
        throw new RuntimeException("PRISM_PROPERTY_PART is {$part}, which is no part.");
    }

    return array_values(array_filter(array_values($examples), fn (int $at): bool => $at % (int) $of[2] === (int) $of[1] - 1, ARRAY_FILTER_USE_KEY));
}

/** @return list<string> */
function earlyEndProviders(): array
{
    $all = array_keys(EARLY_END_ASKS);
    $only = getenv('PRISM_PROPERTY_ONLY') ?: null;
    $without = getenv('PRISM_PROPERTY_WITHOUT') ?: null;

    // A name nobody has would quietly run another set.
    if (array_diff(array_filter([$only, $without]), $all) !== []) {
        throw new RuntimeException('PRISM_PROPERTY_ONLY or PRISM_PROPERTY_WITHOUT names no provider of these tests.');
    }

    return array_values(array_filter($all, fn (string $provider): bool => $provider !== $without && in_array($only, [null, $provider], true)));
}

/**
 * @template T
 *
 * @param  array<int, T>  $values
 * @return T
 */
function earlyEndPick(array $values): mixed
{
    return $values[mt_rand(0, count($values) - 1)];
}

/** @return array{text: string, calls: list<string>, gated: bool, pieces: int, own: bool, mark: bool} */
function earlyEndCase(): array
{
    $calls = [];

    foreach (range(1, mt_rand(1, 2)) as $number) {
        $value = "c{$number}";

        foreach (range(1, mt_rand(1, 6)) as $ignored) {
            $value .= earlyEndPick(['a', 'Z', '0', ' ', '"', '\\', '/', '}', ']', "\n", "\u{FC}", "\u{E9}", "\u{430}", "\u{6F22}", "\u{1F642}"]);
        }

        $calls[] = $value;
    }

    return [
        'text' => earlyEndPick(['{"a":"b"}', "{\"a\":\"\u{6F22}\"}"]),
        'calls' => $calls,
        'gated' => mt_rand(0, 2) === 0,
        // The arguments of a call arrive in this many pieces.
        'pieces' => mt_rand(1, 3),
        // Whether the end stands in a chunk of its own.
        'own' => mt_rand(0, 1) === 1,
        'mark' => mt_rand(0, 3) > 0,
    ];
}

/** The fields that end a reply of the Responses API; for another provider the end is its one word. */
function earlyEndCompleted(string $provider): mixed
{
    return $provider === 'openai' ? ['event' => 'response.completed', 'reply' => ['status' => 'completed'], 'item' => 'completed'] : EARLY_END_ASKS[$provider][0];
}

/**
 * A whole reply as it stands on the wire.
 *
 * @param  array{text: string, calls: list<string>, gated: bool, pieces: int, own: bool, mark: bool}  $case
 */
function earlyEndWhole(string $provider, array $case, mixed $end): string
{
    $json = fn (mixed $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $field = fn (string $name): array => $end === EARLY_END_LEFT_OUT ? [] : [$name => $end];
    $calls = $case['calls'];

    if ($provider === 'anthropic') {
        return $json(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', ...$field('stop_reason'), 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'content' => [
            ['type' => 'text', 'text' => $case['text']],
            ...array_map(fn (string $q, int $i): array => ['type' => 'tool_use', 'id' => "call0000{$i}", 'name' => 'f', 'input' => ['q' => $q]], $calls, array_keys($calls)),
        ]]);
    }

    if (in_array($provider, ['gemini', 'vertex'], true)) {
        return $json(['candidates' => [['content' => ['role' => 'model', 'parts' => [
            ['text' => $case['text']],
            ...array_map(fn (string $q): array => ['functionCall' => ['name' => 'f', 'args' => ['q' => $q]]], $calls),
        ]], ...$field('finishReason')]], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2], 'modelVersion' => 'm']);
    }

    if ($provider === 'ollama') {
        return $json(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $case['text'], ...($calls === [] ? [] : ['tool_calls' => array_map(fn (string $q): array => ['function' => ['name' => 'f', 'arguments' => ['q' => $q]]], $calls)])], 'done' => true, ...$field('done_reason'), 'prompt_eval_count' => 1, 'eval_count' => 1]);
    }

    if ($provider === 'openai') {
        return $json(['id' => 'resp_1', 'object' => 'response', 'model' => 'm', ...$end['reply'], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2], 'output' => [
            ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $case['text'], 'annotations' => []]]],
            ...array_map(fn (string $q, int $i): array => ['id' => "fc_{$i}", 'type' => 'function_call', 'status' => $i === 0 ? $end['item'] : 'completed', 'call_id' => "call_{$i}", 'name' => 'f', 'arguments' => $json(['q' => $q])], $calls, array_keys($calls)),
        ]]);
    }

    $choice = ['message' => ['role' => 'assistant', 'content' => $case['text'], ...($calls === [] ? [] : [
        'tool_calls' => array_map(fn (string $q, int $i): array => ['index' => $i, 'id' => "call0000{$i}", 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => $json(['q' => $q])]], $calls, array_keys($calls)),
    ])], ...$field('finish_reason')];

    return $json($provider === 'qwen'
        ? ['request_id' => 'r', 'output' => ['choices' => [$choice]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
}

/**
 * A streamed reply as it stands on the wire, and the byte after which it has
 * said how it ends, and the one after which its first event is whole.
 *
 * @param  array{text: string, calls: list<string>, gated: bool, pieces: int, own: bool, mark: bool}  $case
 * @return array{0: string, 1: int, 2: int}
 */
function earlyEndStream(string $provider, array $case, mixed $end): array
{
    $json = fn (mixed $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $sse = fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.$json($data)."\n\n";
    $field = fn (string $name): array => $end === EARLY_END_LEFT_OUT ? [] : [$name => $end];
    // The arguments, cut between characters.
    $pieces = fn (string $q): array => array_map(
        implode(...),
        array_chunk($letters = mb_str_split($json(['q' => $q])), max(1, (int) ceil(count($letters) / $case['pieces']))),
    );
    $calls = $case['calls'];
    $frames = [];
    // The frame that says how the reply ends is the last of these, $after comes behind it.
    $after = '';

    if ($provider === 'anthropic') {
        $block = fn (int $index, array $start, array $deltas): string => $sse(['type' => 'content_block_start', 'index' => $index, 'content_block' => $start])
            .implode('', array_map(fn (array $delta): string => $sse(['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]), $deltas))
            .$sse(['type' => 'content_block_stop', 'index' => $index]);
        $frames[] = $sse(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]);
        $frames[] = $block(0, ['type' => 'text', 'text' => ''], [['type' => 'text_delta', 'text' => $case['text']]]);

        foreach ($calls as $i => $q) {
            $frames[] = $block($i + 1, ['type' => 'tool_use', 'id' => "call0000{$i}", 'name' => 'f', 'input' => (object) []], array_map(fn (string $piece): array => ['type' => 'input_json_delta', 'partial_json' => $piece], $pieces($q)));
        }

        $frames[] = $sse(['type' => 'message_delta', 'delta' => [...$field('stop_reason'), 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]]);
        $after = $sse(['type' => 'message_stop']);
    } elseif (in_array($provider, ['gemini', 'vertex'], true)) {
        $chunk = fn (array $part, array $finish): string => $sse(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], ...$finish]]]);
        $parts = [['text' => $case['text']], ...array_map(fn (string $q): array => ['functionCall' => ['name' => 'f', 'args' => ['q' => $q]]], $calls), ...($case['own'] ? [['text' => '']] : [])];

        foreach ($parts as $i => $part) {
            $frames[] = $chunk($part, $i === count($parts) - 1 ? $field('finishReason') : []);
        }
    } elseif ($provider === 'ollama') {
        $line = fn (array $message, array $more): string => $json(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', ...$message], ...$more])."\n";
        $frames[] = $line(['content' => $case['text']], ['done' => false]);

        foreach ($calls as $q) {
            $frames[] = $line(['tool_calls' => [['function' => ['name' => 'f', 'arguments' => ['q' => $q]]]]], ['done' => false]);
        }

        $frames[] = $line([], ['done' => true, ...$field('done_reason'), 'prompt_eval_count' => 1, 'eval_count' => 1]);
    } elseif ($provider === 'openai') {
        $text = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $case['text'], 'annotations' => []]]];
        $response = fn (array $reply, array $output): array => ['id' => 'resp_1', 'object' => 'response', 'model' => 'm', ...$reply, 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]];
        $frames[] = $sse(['type' => 'response.created', 'response' => $response(['status' => 'in_progress'], [])])
            .$sse(['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$text, 'status' => 'in_progress', 'content' => []]])
            .$sse(['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => 'msg_1', 'delta' => $case['text']])
            .$sse(['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $text]);
        $items = [];

        foreach ($calls as $i => $q) {
            $items[] = $item = ['id' => "fc_{$i}", 'type' => 'function_call', 'status' => $i === 0 ? $end['item'] : 'completed', 'call_id' => "call_{$i}", 'name' => 'f', 'arguments' => $json(['q' => $q])];
            $frames[] = $sse(['type' => 'response.output_item.added', 'output_index' => $i + 1, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']])
                .implode('', array_map(fn (string $piece): string => $sse(['type' => 'response.function_call_arguments.delta', 'output_index' => $i + 1, 'item_id' => "fc_{$i}", 'delta' => $piece]), $pieces($q)))
                .$sse(['type' => 'response.function_call_arguments.done', 'output_index' => $i + 1, 'item_id' => "fc_{$i}", 'arguments' => $item['arguments']])
                .$sse(['type' => 'response.output_item.done', 'output_index' => $i + 1, 'item' => $item]);
        }

        $frames[] = $sse(['type' => $end['event'], 'response' => $response($end['reply'], [$text, ...$items])]);
    } else {
        $wrap = fn (array $delta, array $finish): string => $sse($provider === 'qwen'
            ? ['request_id' => 'r', 'output' => ['choices' => [['message' => (object) $delta, ...$finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
            : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) $delta, ...$finish]]]);
        $deltas = [['role' => 'assistant', 'content' => $case['text']]];

        foreach ($calls as $i => $q) {
            $deltas[] = ['tool_calls' => [['index' => $i, 'id' => "call0000{$i}", 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '']]]];

            foreach ($pieces($q) as $piece) {
                $deltas[] = ['tool_calls' => [['index' => $i, 'function' => ['arguments' => $piece]]]];
            }
        }

        // An end beside a text is no form a provider sends, so a reply without a call has it on its own.
        if ($case['own'] || $calls === []) {
            $deltas[] = ['content' => ''];
        }

        foreach ($deltas as $i => $delta) {
            $frames[] = $wrap($delta, $i === count($deltas) - 1 ? $field('finish_reason') : ['finish_reason' => $provider === 'qwen' ? 'null' : null]);
        }

        // Qwen has no end mark.
        $after = $case['mark'] && $provider !== 'qwen' ? "data: [DONE]\n\n" : '';
    }

    $said = implode('', $frames);

    return [$said.$after, strlen(rtrim($said, "\n")), strlen(rtrim($frames[0], "\n"))];
}

/**
 * Asks with one tool that notes its calls. The first request gets this reply, a later one a text.
 *
 * @return array{ran: list<string>, asked: int, requests: list<string>, ends: list<string>, thrown: ?string}
 */
function earlyEndSend(string $provider, string $way, bool $gated, string $reply): array
{
    $name = $provider === 'openai chat' ? 'openai' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');

    $done = ['text' => '{"a":"b"}', 'calls' => [], 'gated' => false, 'pieces' => 1, 'own' => true, 'mark' => true];
    $word = match ($provider) {
        'anthropic' => 'end_turn',
        'gemini', 'vertex' => 'STOP',
        'openai' => earlyEndCompleted('openai'),
        default => 'stop',
    };
    $later = $way === 'stream' ? earlyEndStream($provider, $done, $word)[0] : earlyEndWhole($provider, $done, $word);
    $requests = $ran = $approvals = $ends = [];
    $thrown = null;
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$requests, $reply, $later, $way) {
        $requests[] = $request->body();

        return Http::response(count($requests) === 1 ? $reply : $later, 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
    $tool = Tool::as('f')->for('d')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
        $ran[] = $q;

        return earlyEndResult($q);
    });
    $tools = [$gated ? $tool->requiresApproval() : $tool];
    $text = Prism::text()->using($name, 'm')->withPrompt('go')->withMaxSteps(3)->withTools($tools);
    $structured = Prism::structured()->using($name, 'm')->withPrompt('go')->withMaxSteps(3)->withTools($tools)
        ->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']));

    try {
        if ($way === 'stream') {
            foreach ($text->asStream() as $event) {
                if ($event instanceof ToolApprovalRequestEvent) {
                    $approvals[$event->approvalId] = true;
                }

                if ($event instanceof StreamEndEvent) {
                    $ends[] = $event->finishReason->name;
                }
            }
        } else {
            $response = $way === 'structured' ? $structured->asStructured() : $text->asText();
            $ends[] = $response->finishReason->name;
            $messages = $response instanceof TextResponse ? $response->messages->all() : [];

            foreach ($response->steps as $step) {
                $messages = [...$messages, ...$step->messages];

                foreach ($step->toolApprovalRequests as $approval) {
                    $approvals[$approval->approvalId] = true;
                }
            }

            foreach ($messages as $message) {
                foreach ($message instanceof AssistantMessage ? $message->toolApprovalRequests : [] as $approval) {
                    $approvals[$approval->approvalId] = true;
                }
            }
        }
    } catch (Throwable $failure) {
        $thrown = $failure::class.': '.$failure->getMessage();
    }

    return ['ran' => $ran, 'asked' => count($approvals), 'requests' => $requests, 'ends' => $ends, 'thrown' => $thrown];
}

/** What the tool answers for this argument, in letters every format writes the same way. */
function earlyEndResult(string $q): string
{
    return 'RESULT'.crc32($q).'END';
}

/**
 * Whether nothing of the reply ran, nobody was asked, and no request holds a result.
 *
 * @param  array<string, mixed>  $sent
 */
function earlyEndNothing(array $sent): bool
{
    return $sent['ran'] === [] && $sent['asked'] === 0 && ! str_contains(implode('', $sent['requests']), 'RESULT');
}

/**
 * Whether each call ran once and its result went out, or each was asked about once and none ran.
 *
 * @param  array<string, mixed>  $case
 * @param  array<string, mixed>  $sent
 */
function earlyEndEach(array $case, array $sent): bool
{
    if ($case['gated']) {
        return $sent['ran'] === [] && $sent['asked'] === count($case['calls']) && count($sent['requests']) === 1;
    }

    $ran = $sent['ran'];
    $calls = $case['calls'];
    sort($ran);
    sort($calls);

    return $ran === $calls && $sent['asked'] === 0
        && array_filter($calls, fn (string $q): bool => ! str_contains($sent['requests'][1] ?? '', earlyEndResult($q))) === [];
}

/**
 * @param  array<string, mixed>  $case
 * @param  array<string, mixed>  $sent
 */
function earlyEndFail(int $seed, string $where, array $case, array $sent): never
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR;

    throw new RuntimeException(sprintf(
        "Seed %d, %s\ncase %s\nran %s, asked %d, requests %d, ends %s, thrown %s\nReplay with PRISM_PROPERTY_SEED=%d.",
        $seed, $where, json_encode($case, $flags), json_encode($sent['ran'], $flags), $sent['asked'], count($sent['requests']), json_encode($sent['ends']), $sent['thrown'] ?? 'nothing', $seed,
    ));
}

/** A word that is nearly the word that asks for the calls. */
function earlyEndNearly(string $word): string
{
    return match (mt_rand(0, 12)) {
        0 => strtoupper($word),
        1 => strtolower($word),
        2 => ucfirst(strtolower($word)),
        3 => "{$word} ",
        4 => " {$word}",
        5 => "{$word}\n",
        6 => "{$word}\u{A0}",
        7 => "{$word}\0",
        8 => substr($word, 0, -1),
        9 => $word.$word,
        10 => "{$word},length",
        11 => "\"{$word}\"",
        // A Cyrillic letter that looks like the Latin one.
        default => str_replace(['o', 'O', 'e'], ["\u{43E}", "\u{41E}", "\u{435}"], $word),
    };
}

/** An end that does not ask for the calls to run. */
function earlyEndOther(string $provider, string $way): mixed
{
    $asks = EARLY_END_ASKS[$provider];
    $words = [...EARLY_END_WORDS, 'a_new_reason', bin2hex(chr(mt_rand(0, 255)).chr(mt_rand(0, 255))), str_repeat('x', 300)];
    $noText = [0, 1, '0', 1.5, true, false, [], [$asks[0]], ['reason' => $asks[0]]];

    if ($provider === 'openai') {
        $reasons = ['max_output_tokens', 'content_filter', 'max_messages', 'a_new_reason'];
        $details = ['incomplete_details' => ['reason' => earlyEndPick($reasons)]];

        return match (mt_rand(0, 4)) {
            0 => ['event' => 'response.incomplete', 'reply' => ['status' => 'incomplete', ...earlyEndPick([[], $details, ['incomplete_details' => ['reason' => 'steered']]])], 'item' => earlyEndPick(['completed', 'incomplete'])],
            1 => $way === 'stream' && mt_rand(0, 1) === 0 ? ['event' => 'response.incomplete', 'reply' => earlyEndPick([[], $details]), 'item' => 'completed'] : ['event' => 'response.failed', 'reply' => ['status' => 'failed', 'error' => ['code' => 'server_error', 'message' => 'Down']], 'item' => 'completed'],
            // A status that is none of the three a reply ends with. A completed reply that leaves its status out, or
            // gives null, and names no reason is left out: when the item it lists last is a call marked as completed,
            // that call says that the reply is whole, and it runs. tests/Regression/UnfinishedCallsTest.php has those
            // rows.
            2 => ['event' => earlyEndPick(['response.completed', 'response.incomplete']), 'reply' => ['status' => earlyEndPick(['in_progress', 'queued', 'cancelled', '', earlyEndChanged($asks), ...$noText]), ...earlyEndPick([[], $details])], 'item' => 'completed'],
            // It says it is completed, or leaves its status out, and gives a reason why it is not. One reason is left
            // out here, exactly `max_output_tokens`: such a reply holds finished calls, which run, and only a last
            // call that lost its arguments does not. tests/Regression/CutOffLastCallTest.php has those rows.
            // Details that are no object, and an empty reason, name none, so the calls run; both are left out here.
            3 => ['event' => 'response.completed', 'reply' => [...earlyEndPick([['status' => 'completed'], [], ['status' => null]]), 'incomplete_details' => ['reason' => earlyEndPick(['content_filter', 'max_messages', 'steered', 'a_new_reason', 'MAX_OUTPUT_TOKENS', 'max_output_tokens ', ...$noText])]], 'item' => 'completed'],
            // A call that says of itself that it is not finished.
            default => ['event' => 'response.completed', 'reply' => ['status' => 'completed'], 'item' => earlyEndPick(['incomplete', 'in_progress', 'a_new_status'])],
        };
    }

    // A whole reply of xAI that leaves its finish reason out, exactly these three ways, runs its calls: it is
    // complete, and only the reason is missing. Any other value, such as 0 or false, is not left out.
    $none = $provider === 'xai' && $way !== 'stream' ? [] : [EARLY_END_LEFT_OUT, null, ''];
    // Ollama ends a call with `stop`; a server that writes `tool_calls` means the same.
    $same = $provider === 'ollama' ? [...$asks, 'tool_calls'] : $asks;

    do {
        $end = earlyEndPick([earlyEndPick($words), earlyEndPick($words), earlyEndChanged($asks), earlyEndPick($noText), ...($none === [] ? [] : [earlyEndPick($none)])]);
    } while (in_array($end, $same, true));

    return $end;
}

/** @param  list<string>  $asks */
function earlyEndChanged(array $asks): string
{
    do {
        $word = earlyEndNearly(earlyEndPick($asks));
    } while (in_array($word, [...$asks, 'tool_calls', 'stop'], true));

    return $word;
}

dataset('providers whose replies hold calls', earlyEndProviders());

it('runs no call of a stream that breaks off before the reply asks for it, at whatever byte', function (string $provider): void {
    $everyByte = getenv('PRISM_PROPERTY_EVERY_BYTE') === '1';

    // One stream at every byte is some thousand replies, so three are enough then. Azure gets one, see earlyEndSeeds().
    foreach (array_slice(earlyEndSeeds($provider, 2), 0, $everyByte ? ($provider === 'azure' ? 1 : 3) : null) as $seed) {
        mt_srand($seed);
        $case = earlyEndCase();
        [$body, $asks, $first] = earlyEndStream($provider, $case, earlyEndCompleted($provider));
        $whole = strlen($body);
        $cuts = $everyByte
            ? range(0, $whole)
            : array_unique([0, ...array_map(fn (): int => mt_rand(1, $asks - 1), range(1, 8)), $asks - 1, $asks, $whole]);

        foreach (earlyEndPart($cuts) as $cut) {
            $sent = earlyEndSend($provider, 'stream', $case['gated'], substr($body, 0, $cut));
            $holds = match (true) {
                // Azure asks once more, with the same request, when nothing of a reply has arrived. The second reply
                // is a whole one, so only the call of the first one is of interest: it does not run.
                $provider === 'azure' && $cut < $first && count($sent['requests']) === 2 => earlyEndNothing($sent) && $sent['requests'][0] === $sent['requests'][1],
                // The end has not arrived: only an error may be reported, and nothing is sent again.
                $cut < $asks => earlyEndNothing($sent) && count($sent['requests']) === 1 && array_diff($sent['ends'], ['Error']) === [],
                // It has, but not what follows it: all calls or none.
                $cut < $whole => earlyEndNothing($sent) || earlyEndEach($case, $sent),
                default => earlyEndEach($case, $sent) && $sent['thrown'] === null,
            };

            if (! $holds) {
                earlyEndFail($seed, "{$provider}, broken off after byte {$cut} of {$whole}; the end stands at {$asks}. The last bytes: ".json_encode(substr($body, max(0, $cut - 60), min(60, $cut)), JSON_PARTIAL_OUTPUT_ON_ERROR), $case, $sent);
            }

            // Counts the replies that were tried.
            expect(true)->toBeTrue();
        }
    }
})->with('providers whose replies hold calls');

it('runs the calls of a reply only when the reply ends with a word that asks for them', function (string $provider): void {
    $ways = ['text', 'stream', ...(in_array($provider, ['anthropic', 'mistral', 'openai', 'openrouter', 'requesty'], true) ? ['structured'] : [])];

    foreach (earlyEndPart(earlyEndSeeds($provider, 24)) as $seed) {
        mt_srand($seed);
        $case = earlyEndCase();
        $way = earlyEndPick($ways);
        $asks = mt_rand(0, 3) === 0;
        $end = match (true) {
            ! $asks => earlyEndOther($provider, $way),
            $provider === 'openai' => earlyEndCompleted($provider),
            default => earlyEndPick(EARLY_END_ASKS[$provider]),
        };
        $sent = earlyEndSend($provider, $way, $case['gated'], $way === 'stream' ? earlyEndStream($provider, $case, $end)[0] : earlyEndWhole($provider, $case, $end));

        if ($asks ? ! earlyEndEach($case, $sent) || $sent['thrown'] !== null : ! earlyEndNothing($sent)) {
            earlyEndFail($seed, "{$provider}, {$way}, ended as ".json_encode($end, JSON_PARTIAL_OUTPUT_ON_ERROR).', which '.($asks ? 'asks' : 'does not ask').' for the calls', $case, $sent);
        }

        // Counts the examples that were tried.
        expect(true)->toBeTrue();
    }
})->with('providers whose replies hold calls');

dataset('ways to ask for a reply', ['text', 'structured', 'stream']);
dataset('a call that', ['runs by itself' => [false], 'needs approval' => [true]]);

/**
 * A reply of two calls with this end: what was in it and what came of it.
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function earlyEndTwoCalls(string $provider, string $way, bool $gated, mixed $end): array
{
    $case = ['text' => '{"a":"b"}', 'calls' => ['Bob', 'Ann'], 'gated' => $gated, 'pieces' => 2, 'own' => true, 'mark' => true];

    return [$case, earlyEndSend($provider, $way, $gated, $way === 'stream' ? earlyEndStream($provider, $case, $end)[0] : earlyEndWhole($provider, $case, $end))];
}

// These stand here by name, so that every run tries them. The generated examples hold them too.
it('runs no call of a completed OpenAI reply that gives a reason why it is not complete', function (string $way, bool $gated, array $status, mixed $reason, ?string $finish): void {
    [, $sent] = earlyEndTwoCalls('openai', $way, $gated, ['event' => 'response.completed', 'reply' => [...$status, 'incomplete_details' => ['reason' => $reason]], 'item' => 'completed']);
    $seen = (string) json_encode($sent);

    expect(earlyEndNothing($sent))->toBeTrue($seen)
        ->and($sent['requests'])->toHaveCount(1, $seen)
        // The end the app sees is the one this reason gives an incomplete reply, or an error.
        ->and($sent['thrown'] !== null || ($finish !== null && $sent['ends'] === [$finish]))->toBeTrue($seen);
})->with('ways to ask for a reply')->with('a call that')->with(['completed' => [['status' => 'completed']], 'no status' => [[]], 'a status of null' => [['status' => null]]])->with([
    'filtered' => ['content_filter', 'ContentFilter'],
    'too many messages' => ['max_messages', 'Length'],
    // An error also when the reply is incomplete.
    'steered' => ['steered', null],
    'a new word' => ['a_new_reason', 'Length'],
    'the token limit in capitals' => ['MAX_OUTPUT_TOKENS', 'Length'],
    'zero' => [0, 'Length'],
    'false' => [false, 'Length'],
    'an empty list' => [[], 'Length'],
    'the token limit in a list' => [['max_output_tokens'], 'Length'],
]);

it('runs each call of a completed OpenAI reply that gives no such reason', function (string $way, bool $gated, array $details): void {
    [$case, $sent] = earlyEndTwoCalls('openai', $way, $gated, ['event' => 'response.completed', 'reply' => ['status' => 'completed', ...$details], 'item' => 'completed']);

    expect(earlyEndEach($case, $sent) && $sent['thrown'] === null)->toBeTrue((string) json_encode($sent));
})->with('ways to ask for a reply')->with('a call that')->with([
    'left out' => [[]],
    'null' => [['incomplete_details' => null]],
    'a reason of null' => [['incomplete_details' => ['reason' => null]]],
    'an empty reason' => [['incomplete_details' => ['reason' => '']]],
    'an empty reason and a status of null' => [['status' => null, 'incomplete_details' => ['reason' => '']]],
]);

it('runs no call of an xAI reply whose finish reason is no text', function (string $way, bool $gated, mixed $reason): void {
    [, $sent] = earlyEndTwoCalls('xai', $way, $gated, $reason);

    expect(earlyEndNothing($sent))->toBeTrue((string) json_encode($sent))
        ->and($sent['requests'])->toHaveCount(1);
})->with(['text', 'stream'])->with('a call that')->with(['zero' => [0], 'zero as a text' => ['0'], 'false' => [false], 'an empty list' => [[]]]);

// The one exception to the property for xAI, and the reason why the generated examples leave these three out:
// a whole reply of xAI is complete, and only its finish reason is missing. A stream has no such exception.
it('runs each call of a whole xAI reply that leaves its finish reason out, and none of a stream', function (bool $gated, mixed $reason): void {
    [$case, $sent] = earlyEndTwoCalls('xai', 'text', $gated, $reason);
    [, $streamed] = earlyEndTwoCalls('xai', 'stream', $gated, $reason);

    expect(earlyEndEach($case, $sent) && $sent['thrown'] === null)->toBeTrue((string) json_encode($sent))
        ->and(earlyEndNothing($streamed))->toBeTrue((string) json_encode($streamed));
})->with('a call that')->with(['left out' => [EARLY_END_LEFT_OUT], 'null' => [null], 'empty' => ['']]);
