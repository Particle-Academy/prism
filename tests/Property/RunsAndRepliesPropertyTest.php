<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Property\FakeProvider;
use Tests\Property\FakeTransport;

/*
 * Properties of whole runs, for each provider and as text, stream and
 * structured where it has them:
 *
 * 1. a tool runs at most once for a call that arrived, with the arguments of
 *    that call, and never by itself when the app has to act first;
 * 2. a run never sends the same request twice in a row, and a forced tool
 *    choice is forced once in a turn, also when the turn waited;
 * 3. an error in a body with status 200 is never a good answer, and an empty
 *    error field is no error;
 * 4. the counts a stream reports are those the server sent, also when the
 *    stream is refused, and the places where its bytes are cut change nothing;
 * 5. Anthropic: a document split over text blocks reads as in one block, and no
 *    other document is returned;
 * 6. Gemini: a result goes back with the id of its own call;
 * 7. a reply reads the same whole and as a stream;
 * 8. an error without a reason is no good answer by itself, and changes nothing
 *    beside one;
 * 9. a stream that breaks off behind its calls and the reason of its end runs
 *    each call once, and one that breaks off before that runs none, as does one
 *    that the app stops;
 * 10. OpenAI: an error event is told the same in both of its shapes;
 * 11. a request goes only to the provider's own address.
 *
 * The checks know the replies they wrote and look only at the requests, the
 * tools that ran and what the app was given. tests/Property/FakeProvider.php
 * writes the replies.
 *
 * Env: PRISM_PROPERTY_EXAMPLES (examples per provider and property, default
 * small), PRISM_PROPERTY_BASE_SEED, PRISM_PROPERTY_SEED (replay exactly one),
 * PRISM_PROPERTY_ONLY (one provider), PRISM_PROPERTY_WITHOUT (all but one),
 * PRISM_PROPERTY_PART (2/3: the second of three equal parts of the examples),
 * PRISM_PROPERTY_OPEN (0: the differences runPropertyIsOpen() lists pass; all
 * else has to be green).
 * A failure prints the seed and the smallest case found. Each example counts
 * as one assertion.
 */

function runPropertyInt(string $name, int $default): int
{
    $value = getenv($name);

    return $value !== false && preg_match('/\A\d{1,10}\z/', $value) === 1 ? (int) $value : $default;
}

/** @param  list<string>  $all */
function runPropertyProviders(array $all): array
{
    $only = getenv('PRISM_PROPERTY_ONLY') ?: null;
    $without = getenv('PRISM_PROPERTY_WITHOUT') ?: null;

    // A name nobody has would quietly run another set.
    if (array_diff(array_filter([$only, $without]), [...FakeProvider::ALL, ...FakeProvider::OTHERS]) !== []) {
        throw new RuntimeException('PRISM_PROPERTY_ONLY or PRISM_PROPERTY_WITHOUT names no provider of these tests.');
    }

    // A test without an example of its own is skipped.
    return array_values(array_filter($all, fn (string $provider): bool => $provider !== $without && in_array($only, [null, $provider], true))) ?: ['none'];
}

/**
 * Tries the property on the examples of this provider.
 *
 * @param  callable(): array<string, mixed>  $generate
 * @param  callable(array<string, mixed>): ?string  $check  what is wrong, or null
 */
function runProperty(string $property, string $provider, callable $generate, callable $check, int $examples = 12): void
{
    if (runPropertyProviders([$provider]) === ['none']) {
        test()->markTestSkipped('No provider of this run.');
    }

    $base = runPropertyInt('PRISM_PROPERTY_BASE_SEED', 158) + crc32("{$property} {$provider}");
    $number = max(1, runPropertyInt('PRISM_PROPERTY_EXAMPLES', $examples));
    // The Azure client waits at the end of a stream that is cut off.
    $number = ($provider === 'azure' && in_array($property, ['errors', 'refused', 'hollow'], true)) || (str_starts_with($provider, 'azure') && $property === 'broken off') ? max(1, intdiv($number, 10)) : $number;
    $seeds = getenv('PRISM_PROPERTY_SEED') !== false
        ? [runPropertyInt('PRISM_PROPERTY_SEED', 0)]
        : array_map(fn (int $at): int => ($base + $at * 7919) & 0x7FFFFFFF, range(0, $number - 1));
    $part = getenv('PRISM_PROPERTY_PART') ?: '1/1';

    if (preg_match('/\A([1-9])\/([1-9])\z/', $part, $of) !== 1 || $of[1] > $of[2]) {
        throw new RuntimeException("PRISM_PROPERTY_PART is {$part}, which is no part.");
    }

    $failures = [];

    foreach ($seeds as $at => $seed) {
        if ($at % (int) $of[2] !== (int) $of[1] - 1) {
            continue;
        }

        mt_srand($seed);
        $case = $generate();

        $wrong = $check($case);

        if ($wrong !== null && ! isset($failures[$kind = runPropertyKind($case, $wrong)])) {
            [$case, $wrong] = runPropertySmaller($case, $wrong, $check, str_starts_with($provider, 'azure') ? 8 : 300);
            $failures[$kind] = "{$provider}, seed {$seed}: {$wrong}\nsmallest case ".json_encode($case, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\nReplay with PRISM_PROPERTY_ONLY='{$provider}' PRISM_PROPERTY_SEED={$seed}.";
        }

        expect(true)->toBeTrue();
    }

    if ($failures !== []) {
        throw new RuntimeException(count($failures)." ways to fail.\n".implode("\n\n", array_slice($failures, 0, 12)));
    }

    expect($seeds)->not->toBeEmpty();
}

/**
 * The differences these properties found and that stay for now. They are let
 * pass only when PRISM_PROPERTY_OPEN is 0, to see that nothing else fails.
 */
function runPropertyIsOpen(string $difference, string $provider): bool
{
    return getenv('PRISM_PROPERTY_OPEN') === '0' && in_array($provider, match ($difference) {
        // Reasoning is not reported, or not counted as output. The server then reports none.
        'reasoning' => ['azure', 'azure v1', 'openai chat', 'requesty', 'vertex'],
        // A count that was left out is reported as nought, or a nought as left out.
        'nought' => ['azure', 'azure v1', 'openai chat', 'requesty'],
        // The whole reply throws, and the stream ends with the reason.
        'throws at length' => ['azure', 'azure v1', 'openai', 'qwen'],
        'throws at filter' => ['azure', 'azure v1', 'openai chat', 'qwen'],
        // A stream that stops at its last step behind calls ends as `Stop`.
        'stop behind calls' => ['openai chat', 'requesty', 'vertex'],
        // The whole reply reads no counts.
        'whole without counts' => ['replicate'],
        // A whole call behind the end of its reply, in a chunk of its own.
        // An error behind the end of a reply is not told, and was not before this change either.
        'error behind a text' => ['ollama'],
        'error behind calls and an end of its own' => ['groq', 'mistral', 'ollama', 'openai chat', 'requesty'],
        'error behind calls' => ['azure', 'azure v1', 'gemini', 'groq', 'mistral', 'ollama', 'openai chat', 'qwen', 'requesty', 'vertex'],
        'call behind the end' => ['groq', 'mistral', 'openai chat', 'openrouter', 'requesty'],
    }, true);
}

/** What sort of failure this is, so that one run names each sort once. */
function runPropertyKind(array $case, string $wrong): string
{
    $reply = $case['reply'] ?? $case['last'] ?? [];
    $error = $reply['error'] ?? null;

    return json_encode([preg_replace('/[0-9{].*/s', '', $wrong), $case['way'] ?? null, $case['how'] ?? null, $reply['end'] ?? null, $error === FakeProvider::LEFT_OUT ? null : get_debug_type($error).($error ? '' : ' empty'), is_string($reply['at'] ?? null)]);
}

/**
 * Takes parts away from a case for as long as it still fails.
 *
 * @param  callable(array<string, mixed>): ?string  $check
 * @return array{0: array<string, mixed>, 1: string}
 */
function runPropertySmaller(array $case, string $wrong, callable $check, int $most): array
{
    $tries = 0;
    // A smaller case has to fail in the same way.
    $kind = fn (string $message): string => (string) preg_replace('/[0-9{].*/s', '', $message);

    do {
        $smaller = false;

        foreach (runPropertyVariants($case) as $variant) {
            if (++$tries > $most) {
                break;
            }

            try {
                $still = $check($variant);
            } catch (Throwable) {
                // A case that is no case any more.
                continue;
            }

            if ($still !== null && $kind($still) === $kind($wrong)) {
                [$case, $wrong, $smaller] = [$variant, $still, true];

                break;
            }
        }
    } while ($smaller && $tries <= $most);

    return [$case, $wrong];
}

/** @return Generator<array<array-key, mixed>> */
function runPropertyVariants(array $value): Generator
{
    foreach ($value as $key => $inner) {
        if (is_int($key)) {
            yield array_values(array_diff_key($value, [$key => true]));
        }
    }

    foreach ($value as $key => $inner) {
        $variants = match (true) {
            is_array($inner) => runPropertyVariants($inner),
            in_array($key, ['text', 'q'], true) && is_string($inner) && mb_strlen($inner) > 1 => [mb_substr($inner, 0, intdiv(mb_strlen($inner), 2)), mb_substr($inner, intdiv(mb_strlen($inner), 2))],
            in_array($key, ['pieces', 'maxSteps'], true) && $inner > 1 => [$inner - 1],
            in_array($key, ['n', 'b', 'raw'], true) => [null],
            default => [],
        };

        foreach ($variants as $variant) {
            if ($variant === null) {
                yield array_diff_key($value, [$key => true]);
            } else {
                yield [...$value, $key => $variant];
            }
        }
    }
}

/**
 * @template T
 *
 * @param  array<int, T>  $values
 * @return T
 */
function runPropertyPick(array $values): mixed
{
    return $values[mt_rand(0, count($values) - 1)];
}

function runPropertyChance(int $in): bool
{
    return mt_rand(1, $in) === 1;
}

function runPropertyLetters(int $most): string
{
    $text = '';

    for ($left = mt_rand(0, $most); $left > 0; $left--) {
        $text .= runPropertyPick(['a', 'Z', '0', ' ', '"', '\\', '/', '{', '}', '[', ']', ':', ',', "\n", "\u{FC}", "\u{430}", "\u{6F22}", "\u{1F642}"]);
    }

    return $text;
}

/** @return array<string, mixed> */
function runPropertyCall(int $number, array $names = ['look', 'look', 'find', 'send', 'send', 'pay', 'show']): array
{
    return ['id' => sprintf('call%05d', $number), 'name' => runPropertyPick($names), 'args' => [
        'q' => "c{$number}".runPropertyLetters(6),
        ...(runPropertyChance(2) ? ['n' => runPropertyPick([0, 1, 100, 101, 5000, -3, 0.5, 9007199254740993])] : []),
        ...(runPropertyChance(4) ? ['b' => runPropertyChance(2)] : []),
    ]];
}

/** @return array{in: int, cached: ?int, out: int, thoughts: ?int} */
function runPropertyUsage(string $provider): array
{
    $breaks = FakeProvider::breaksDown($provider);
    $out = mt_rand(1, 900);
    $usage = ['in' => mt_rand(1, 5000), 'cached' => $breaks['cached'] && runPropertyChance(2) ? runPropertyPick([0, mt_rand(1, 3000)]) : null, 'out' => $out, 'thoughts' => $breaks['thoughts'] && runPropertyChance(2) ? mt_rand(0, $out) : null];

    return runPropertyIsOpen('reasoning', $provider) ? [...$usage, 'thoughts' => null] : $usage;
}

function runPropertyText(string $way): string
{
    return $way === 'structured' ? FakeProvider::json(['a' => runPropertyLetters(8)]) : 't'.runPropertyLetters(12).'.';
}

/** @param  array<string, mixed>  $more */
function runPropertyReply(string $provider, string $way, array $more = []): array
{
    return FakeProvider::reply(runPropertyText($way), ['usage' => runPropertyUsage($provider), 'pieces' => mt_rand(1, 4), 'own' => runPropertyChance(2), ...$more]);
}

/** The calls, without their ids and in one order. */
function runPropertySorted(array $calls): array
{
    $calls = array_map(function (array $call): string {
        ksort($call[1]);

        return FakeProvider::json($call);
    }, $calls);
    sort($calls);

    return $calls;
}

/** What is in the first list more often than in the second. */
function runPropertyExtra(array $calls, array $allowed): array
{
    $allowed = array_count_values(runPropertySorted($allowed));

    return array_values(array_filter(runPropertySorted($calls), function (string $call) use (&$allowed): bool {
        $allowed[$call] = ($allowed[$call] ?? 0) - 1;

        return $allowed[$call] < 0;
    }));
}

/** @param  list<string>  $bodies */
function runPropertyRepeat(array $bodies): ?string
{
    foreach ($bodies as $at => $body) {
        if ($at > 0 && $body === $bodies[$at - 1]) {
            return "request {$at} is the one before it again: {$body}";
        }
    }

    return null;
}

/** What a person sees of a run, for a message. */
function runPropertySeen(array $run): string
{
    return json_encode(['requests' => count($run['bodies']), ...array_diff_key($run, ['bodies' => 1, 'messages' => 1, 'lists' => 1])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** The answers of the app to a step that waits, and what may run then. */
function runPropertyAnswers(array $run, array $reply, array $yes): array
{
    $decisions = $approved = $results = [];

    foreach (FakeProvider::questions($run['messages']) as $at => [$request, $call]) {
        $decisions[] = new ToolApprovalResponse($request->approvalId, $yes[$at] ?? true, 'Not now');

        if ($yes[$at] ?? true) {
            $approved[] = [$call->name, $call->arguments()];
        }
    }

    foreach ($run['steps'][array_key_last($run['steps'])]['calls'] as $call) {
        if ($call['name'] === 'show') {
            $message = runPropertyStored($run['messages'], $call['id']);
            $results[] = new ToolResult($call['id'], 'show', $call['args'], FakeProvider::result($call['args']['q']), $message->resultId);
        }
    }

    return [new ToolResultMessage($results, $decisions), $approved];
}

function runPropertyStored(array $messages, string $id): ToolCall
{
    foreach (array_reverse($messages) as $message) {
        foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
            if ($call->id === $id) {
                return $call;
            }
        }
    }

    throw new RuntimeException("The messages hold no call {$id}.");
}

/** A reply without a call does not end with one; a case made smaller can hold that. */
function runPropertyEnds(array $script): array
{
    $script = array_map(fn (array $reply): array => $reply['calls'] === [] && $reply['end'] === 'calls' ? [...$reply, 'end' => 'stop'] : $reply, $script);

    return array_values(array_filter($script, fn (array $reply, int $at): bool => $reply['calls'] !== [] || $at === count($script) - 1, ARRAY_FILTER_USE_BOTH));
}

dataset('providers that run tools', runPropertyProviders(array_keys(FakeProvider::TOOLS)));
dataset('providers that answer', runPropertyProviders(FakeProvider::ALL));

it('runs each call of a reply at most once, with its own arguments, and none that waits', function (string $provider): void {
    runProperty('tools', $provider, function () use ($provider): array {
        $way = runPropertyPick(FakeProvider::TOOLS[$provider]);
        $number = 0;
        $odd = runPropertyPick(['', '', '', '', 'same ids', 'unknown', 'broken']);
        $script = [];

        foreach (range(1, mt_rand(1, 3)) as $step) {
            $calls = array_map(function () use (&$number): array {
                return runPropertyCall(++$number);
            }, range(1, mt_rand(1, 3)));
            $at = mt_rand(0, count($calls) - 1);

            if ($odd === 'same ids') {
                $calls = array_map(fn (array $call): array => [...$call, 'id' => $calls[0]['id']], $calls);
            } elseif ($odd === 'unknown') {
                $calls[$at]['name'] = 'other';
            } elseif ($odd === 'broken') {
                $whole = FakeProvider::json($calls[$at]['args']);
                $calls[$at]['raw'] = mb_substr($whole, 0, mt_rand(1, mb_strlen($whole) - 1));
            }

            $script[] = runPropertyReply($provider, $way, ['calls' => $calls, 'end' => 'calls', ...(runPropertyChance(3) ? ['text' => ''] : [])]);
        }

        return ['way' => $way, 'odd' => $odd, 'maxSteps' => mt_rand(1, 5), 'script' => $script, 'yes' => array_map(fn (): bool => runPropertyChance(2), range(1, 9))];
    }, function (array $case) use ($provider): ?string {
        ['way' => $way, 'odd' => $odd, 'script' => $script] = $case;
        $script = runPropertyEnds($script);
        // Only a provider that writes arguments as a text can send a part of them.
        $broken = fn (array $call): bool => isset($call['raw']) && (! in_array($provider, ['gemini', 'vertex', 'ollama'], true) && ($provider !== 'anthropic' || $way === 'stream'));
        $last = FakeProvider::reply('{"a":"done"}');
        $sent = [];
        // A request that offers no tool gets no call.
        $run = FakeProvider::run($provider, $way, function (int $at, array $body) use ($script, $last, &$sent): array {
            return $sent[] = isset($body['tools']) || isset($body['parameters']['tools']) ? ($script[$at] ?? $last) : $last;
        }, $case['maxSteps']);
        $seen = runPropertySeen($run);
        $requests = count($run['bodies']);
        $free = [];

        foreach ($sent as $at => $reply) {
            $mine = array_filter($reply['calls'], fn (array $call): bool => ! FakeProvider::waits($call) && $call['name'] !== 'other' && ! $broken($call));
            $free = [...$free, ...array_map(fn (array $call): array => [$call['name'], $call['args']], array_values($mine))];

            if ($at < $requests - 1 && $odd !== 'broken' && array_filter($reply['calls'], FakeProvider::waits(...)) !== []) {
                return "the run went on although reply {$at} holds a call that waits; {$seen}";
            }
        }

        if (($extra = runPropertyExtra($run['ran'], $free)) !== []) {
            return 'this ran and no reply asked for it to run now: '.implode(', ', $extra)."; {$seen}";
        }

        if (($repeat = runPropertyRepeat($run['bodies'])) !== null) {
            return $repeat;
        }

        if ($odd !== '') {
            return null;
        }

        if ($run['thrown'] !== null || $run['errors'] !== []) {
            return "a good run ends with an error; {$seen}";
        }

        // Each step the run went on from ran all its calls, and told the provider their results.
        foreach (array_slice($sent, 0, $requests - 1) as $at => $reply) {
            foreach ($reply['calls'] as $call) {
                if (runPropertyExtra([[$call['name'], $call['args']]], $run['ran']) !== []) {
                    return "a call of reply {$at} did not run; {$seen}";
                }

                if (! str_contains($run['bodies'][$at + 1], FakeProvider::result($call['args']['q']))) {
                    return "the result of a call of reply {$at} was not sent; {$seen}";
                }
            }
        }

        $waiting = end($sent) ?: null;

        if ($waiting === null || array_filter($waiting['calls'], FakeProvider::waits(...)) === []) {
            return null;
        }

        // The app answers, and the run goes on.
        [$answer, $approved] = runPropertyAnswers($run, $waiting, $case['yes']);
        $asked = array_filter($waiting['calls'], fn (array $call): bool => FakeProvider::waits($call) && $call['name'] !== 'show');

        if (count($answer->toolApprovalResponses) !== count($asked)) {
            return 'the app was not asked once for each call that waits; '.$seen;
        }

        $resumed = FakeProvider::run($provider, $way, fn (): array => $last, 3, [...$run['messages'], $answer]);
        $seen = runPropertySeen($resumed);

        return match (true) {
            $resumed['thrown'] !== null || $resumed['errors'] !== [] => "a good resume ends with an error; {$seen}",
            runPropertySorted($resumed['ran']) !== runPropertySorted($approved) => 'approved was '.json_encode($approved)."; {$seen}",
            // Mistral asks for a structured answer once more.
            count($resumed['bodies']) !== ($provider === 'mistral' && $way === 'structured' ? 2 : 1) => "the resumed run sent more than one request; {$seen}",
            $resumed['bodies'][0] === $run['bodies'][$requests - 1] => 'the resumed run sent the last request again',
            default => null,
        };
    });
})->with('providers that run tools');

it('hands over the calls of a reply as a list that starts at nought', function (string $provider): void {
    runProperty('lists', $provider, function () use ($provider): array {
        $way = runPropertyPick(array_values(array_diff(FakeProvider::TOOLS[$provider], ['stream'])));

        return ['way' => $way, 'last' => runPropertyReply($provider, $way, ['calls' => [runPropertyCall(1), runPropertyCall(2)], 'end' => 'calls', ...(runPropertyChance(2) ? ['text' => ''] : [])])];
    }, function (array $case) use ($provider): ?string {
        $run = FakeProvider::run($provider, $case['way'], fn (int $at): array => $at === 0 ? $case['last'] : FakeProvider::reply('{"a":"done"}'), 1);

        return $run['lists'] ? null : 'the calls do not start at 0';
    });
})->with('providers that run tools');

it('never sends the same request twice in a row, whatever the replies are', function (string $provider): void {
    runProperty('requests', $provider, function () use ($provider): array {
        $way = runPropertyPick(FakeProvider::TOOLS[$provider]);
        $number = 0;

        return ['way' => $way, 'maxSteps' => mt_rand(2, 6), 'script' => array_map(function () use ($provider, $way, &$number): array {
            $calls = runPropertyChance(3) ? [] : array_map(function () use (&$number): array {
                return runPropertyCall(++$number, ['look', 'find', 'other']);
            }, range(1, mt_rand(1, 2)));
            // An end that asks for calls, with none in the reply, is one of them.
            $reply = runPropertyReply($provider, $way, ['calls' => $calls, 'end' => runPropertyPick(['calls', 'calls', 'calls', 'stop', 'length', 'filter'])]);

            return runPropertyChance(4) && ($calls !== [] || ! str_starts_with($provider, 'azure')) ? [...$reply, 'text' => ''] : $reply;
        }, range(1, mt_rand(1, 3)))];
    }, function (array $case) use ($provider): ?string {
        // The server goes on with its last reply for as long as it is asked.
        $run = FakeProvider::run($provider, $case['way'], fn (int $at): array => $case['script'][min($at, count($case['script']) - 1)], $case['maxSteps']);

        return runPropertyRepeat($run['bodies']);
    });
})->with('providers that run tools');

/** The tool a request forces, `*` for any one, or null. */
function runPropertyForced(array $body): ?string
{
    $choice = $body['tool_choice'] ?? null;
    $gemini = ($body['tool_config'] ?? $body['toolConfig'] ?? [])['function_calling_config'] ?? ($body['toolConfig'] ?? $body['tool_config'] ?? [])['functionCallingConfig'] ?? null;

    if ($gemini !== null) {
        return strtoupper((string) ($gemini['mode'] ?? '')) === 'ANY' ? ($gemini['allowedFunctionNames'][0] ?? $gemini['allowed_function_names'][0] ?? '*') : null;
    }

    return match (true) {
        in_array($choice, [null, 'auto', 'none'], true) => null,
        is_string($choice) => '*',
        in_array($choice['type'] ?? null, ['auto', 'none'], true) => null,
        default => $choice['name'] ?? $choice['function']['name'] ?? '*',
    };
}

it('forces a tool once in a turn, also when the turn waited', function (string $provider): void {
    runProperty('choice', $provider, function () use ($provider): array {
        // These take the name of a tool, and no choice of any tool.
        $named = in_array($provider, ['deepseek', 'openrouter', 'requesty'], true);
        $number = 0;

        return [
            'way' => runPropertyPick(FakeProvider::TOOLS[$provider]),
            'choice' => $named || runPropertyChance(2) ? runPropertyPick(['look', 'pay', 'show', 'send']) : '*',
            // What the model calls when it may choose, and then it answers.
            'calls' => array_map(function () use (&$number): array {
                return runPropertyCall(++$number);
            }, mt_rand(0, 2) === 0 ? [] : range(1, mt_rand(1, 2))),
            'any' => runPropertyPick(['look', 'pay', 'show']),
            'yes' => [runPropertyChance(2)],
        ];
    }, function (array $case) use ($provider): ?string {
        $forced = $number = 0;
        $free = $case['calls'];
        $messages = null;
        $requests = [];
        // This model does what the request says.
        $server = function (int $at, array $body) use (&$forced, &$number, &$free, $case): array {
            $tool = runPropertyForced($body);

            if ($tool !== null) {
                $forced++;
                $tool = $tool === '*' ? $case['any'] : $tool;

                return FakeProvider::reply('', ['calls' => [['id' => sprintf('forced%03d', ++$number), 'name' => $tool, 'args' => ['q' => "f{$number}", 'n' => 500]]], 'end' => 'calls']);
            }

            $call = array_shift($free);

            return $call === null ? FakeProvider::reply('{"a":"done"}') : FakeProvider::reply('', ['calls' => [$call], 'end' => 'calls']);
        };

        for ($sends = 1; $sends <= 8; $sends++) {
            $run = FakeProvider::run($provider, $case['way'], $server, 10, $messages, $case['choice'] === '*' ? ToolChoice::Any : $case['choice']);
            $requests = [...$requests, ...$run['bodies']];
            $seen = runPropertySeen($run);

            if ($run['thrown'] !== null || $run['errors'] !== []) {
                return "the run ends with an error; {$seen}";
            }

            if ($forced !== 1) {
                return "the tool was forced {$forced} times after {$sends} sends; {$seen}";
            }

            if ($run['finish'] === 'Stop') {
                break;
            }

            [$answer] = runPropertyAnswers($run, [], $case['yes']);
            $messages = [...$run['messages'], $answer];
        }

        return runPropertyRepeat($requests) ?? match (true) {
            $sends > 8 => 'the turn does not end',
            // One forces, one for each call of the model's own, and the answer. Mistral asks for a structured answer once more.
            count($requests) !== count($case['calls']) + ($provider === 'mistral' && $case['way'] === 'structured' ? 3 : 2) => 'the turn took '.count($requests).' requests',
            default => null,
        };
    });
})->with(runPropertyProviders(array_values(array_diff(array_keys(FakeProvider::TOOLS), ['ollama', 'qwen']))));

/** @return list<string> */
function runPropertyWays(string $provider): array
{
    return ['text', 'stream', 'structured'];
}

it('never gives an error for a good answer, or a good answer for an error', function (string $provider): void {
    runProperty('errors', $provider, function () use ($provider): array {
        $way = runPropertyPick(runPropertyWays($provider));
        $bad = ! runPropertyChance(3);
        $text = 'E'.runPropertyLetters(6);
        $errors = match ($provider) {
            'ollama' => [$text],
            default => [$text, ['code' => 503], ['message' => null, 'code' => 'c1'], ['message' => $text], ['message' => $text, 'type' => 'server_error', 'code' => 'c1'], ['code' => 503, 'message' => $text], ['code' => 'c1'], ['type' => 'overloaded_error']],
        };

        return [
            'way' => $way,
            'reply' => runPropertyReply($provider, $way, [
                'error' => $bad ? runPropertyPick($errors) : runPropertyPick([FakeProvider::LEFT_OUT, null, '', [], ['message' => null, 'code' => null], ['message' => '', 'type' => ''], ['message' => '', 'code' => null, 'details' => []]]),
                // In a whole body the error is the only thing or stands beside an answer.
                'at' => match (true) {
                    ! $bad => null,
                    $way === 'stream' && $provider !== 'replicate' => runPropertyPick(['alone', 0, 0.5, 1, ...($provider === 'perplexity' ? [null] : [])]),
                    default => runPropertyPick(['alone', null]),
                },
            ]),
            'bad' => $bad,
        ];
    }, function (array $case) use ($provider): ?string {
        if ($case['way'] === 'structured' && ! is_array(json_decode((string) $case['reply']['text'], true))) {
            return null;
        }

        $run = FakeProvider::run($provider, $case['way'], fn (): array => $case['reply'], 3, withTools: false);
        $told = $run['thrown'] !== null || $run['errors'] !== [] || $run['finish'] === 'Error';

        return match (true) {
            $case['bad'] && ! $told => 'the error is not told; '.runPropertySeen($run),
            ! $case['bad'] && ($told || $run['finish'] !== 'Stop') => 'a good answer is an error; '.runPropertySeen($run),
            ! $case['bad'] && $case['way'] === 'structured' && $run['structured'] !== json_decode((string) $case['reply']['text'], true) => 'another document was read; '.runPropertySeen($run),
            ! $case['bad'] && $case['way'] !== 'structured' && $run['text'] !== $case['reply']['text'] => 'another text was read; '.runPropertySeen($run),
            // Replicate is asked for the prediction until it is done.
            $provider !== 'replicate' && count($run['bodies']) !== 1 => 'more than one request; '.runPropertySeen($run),
            default => null,
        };
    });
})->with('providers that answer');

/** What a stream tells of an error that comes behind a whole reply. */
function runPropertyBehind(string $provider, array $case): ?string
{
    $run = FakeProvider::run($provider, 'stream', fn (int $at): array => $at === 0 ? [...$case['last'], 'after' => $case['error']] : FakeProvider::reply('done.'), 2);

    return $run['thrown'] !== null || $run['errors'] !== [] || $run['finish'] === 'Error' ? null : 'the error behind the end is not told; '.runPropertySeen($run);
}

it('tells an error behind the end of a reply', function (string $provider): void {
    runProperty('behind', $provider, function () use ($provider): array {
        $calls = isset(FakeProvider::TOOLS[$provider]) && runPropertyChance(2) ? [runPropertyCall(1, ['look', 'find'])] : [];
        $text = 'E'.runPropertyLetters(4);

        return ['last' => runPropertyReply($provider, 'stream', ['calls' => $calls, 'end' => $calls === [] ? 'stop' : 'calls']), 'error' => $provider === 'ollama' ? $text : runPropertyPick([['message' => $text], ['code' => 'c1', 'message' => $text, 'type' => 'server_error']])];
    }, function (array $case) use ($provider): ?string {
        $difference = match (true) {
            $case['last']['calls'] === [] => 'error behind a text',
            $case['last']['own'] => 'error behind calls and an end of its own',
            default => 'error behind calls',
        };

        return runPropertyIsOpen($difference, $provider) ? null : runPropertyBehind($provider, $case);
    });
})->with(runPropertyProviders(array_values(array_diff(FakeProvider::ALL, ['replicate']))));

it('runs a whole call behind the end of its reply once, or says that it did not', function (string $provider): void {
    runProperty('late', $provider, fn (): array => ['last' => runPropertyReply($provider, 'stream', ['calls' => array_map(fn (int $at): array => runPropertyCall($at, ['look', 'find']), range(1, mt_rand(1, 2))), 'end' => runPropertyPick(['calls', 'stop']), 'late' => true])], function (array $case) use ($provider): ?string {
        $run = FakeProvider::run($provider, 'stream', fn (int $at): array => $at === 0 ? $case['last'] : FakeProvider::reply('done.'), 2);
        $sent = array_map(fn (array $call): array => [$call['name'], $call['args']], $case['last']['calls']);
        $told = $run['thrown'] !== null || $run['errors'] !== [] || $run['finish'] === 'Error';

        return match (true) {
            runPropertyExtra($run['ran'], $sent) !== [] => 'this ran and no reply asked for it; '.runPropertySeen($run),
            runPropertyRepeat($run['bodies']) !== null => runPropertyRepeat($run['bodies']),
            $told || runPropertySorted($run['ran']) === runPropertySorted($sent) || runPropertyIsOpen('call behind the end', $provider) => null,
            default => 'a call was lost without a word; '.runPropertySeen($run),
        };
    });
})->with(runPropertyProviders(['azure', 'azure v1', 'deepseek', 'groq', 'mistral', 'openai chat', 'openrouter', 'qwen', 'requesty', 'xai', 'z']));

/** Whether the stream of this provider tells where a step starts and ends. */
function runPropertyTellsSteps(string $provider): bool
{
    return ! in_array($provider, ['azure', 'azure v1', 'replicate'], true);
}

/** Adds up counts; what nobody reported stays null. */
function runPropertySum(array $counts): array
{
    $sum = ['in' => 0, 'cached' => null, 'out' => 0, 'thoughts' => null];

    foreach (array_filter($counts) as $count) {
        foreach ($sum as $key => $value) {
            $sum[$key] = $count[$key] === null ? $value : ($value ?? 0) + $count[$key];
        }
    }

    return $sum;
}

/** The counts as numbers: a count nobody reported adds nothing. */
function runPropertyNumbers(?array $counts): ?array
{
    return $counts === null ? null : array_map(intval(...), $counts);
}

/** @return array<string, mixed> */
function runPropertyUsageCase(string $provider): array
{
    $number = 0;
    $tools = isset(FakeProvider::TOOLS[$provider]);

    return [
        'script' => array_map(function () use ($provider, $tools, &$number): array {
            $calls = ! $tools ? [] : array_map(function () use (&$number): array {
                return runPropertyCall(++$number, ['look', 'find']);
            }, range(1, mt_rand(1, 2)));

            return runPropertyReply($provider, 'stream', ['calls' => $calls, 'end' => $calls === [] ? 'stop' : 'calls']);
        }, $tools && ! runPropertyChance(3) ? range(1, mt_rand(1, 2)) : []),
        'last' => runPropertyReply($provider, 'stream'),
    ];
}

it('reads a stream the same in whatever parts its bytes arrive', function (string $provider): void {
    runProperty('parts', $provider, fn (): array => [...runPropertyUsageCase($provider), 'sizes' => array_map(fn (): int => runPropertyPick([1, 1, 2, 3, 7, 20, 200]), range(1, mt_rand(1, 300)))], function (array $case) use ($provider): ?string {
        $replies = runPropertyEnds([...$case['script'], $case['last']]);
        $whole = FakeProvider::run($provider, 'stream', fn (int $at): array => $replies[$at], 5);
        $parts = FakeProvider::run($provider, 'stream', fn (int $at): mixed => FakeProvider::inParts(implode('', FakeProvider::frames($provider, $replies[$at])), $case['sizes']), 5);
        $seen = fn (array $run): array => array_diff_key($run, ['messages' => 1, 'failure' => 1]);

        return runPropertyWithoutMadeIds($seen($parts)) === runPropertyWithoutMadeIds($seen($whole)) ? null : 'in parts '.runPropertySeen($parts).' and in one '.runPropertySeen($whole);
    });
})->with(runPropertyProviders(array_values(array_diff(FakeProvider::ALL, ['replicate']))));

it('adds up the counts the server sent', function (string $provider): void {
    runProperty('usage', $provider, fn (): array => runPropertyUsageCase($provider), function (array $case) use ($provider): ?string {
        $replies = runPropertyEnds([...$case['script'], $case['last']]);
        $whole = FakeProvider::run($provider, 'stream', fn (int $at): array => $replies[$at], 5);
        $expected = runPropertySum(array_column($replies, 'usage'));

        return match (true) {
            $whole['thrown'] !== null || $whole['errors'] !== [] => 'a good stream ends with an error; '.runPropertySeen($whole),
            runPropertyNumbers($whole['usage']) !== runPropertyNumbers($expected) => 'the server sent '.json_encode($expected).'; '.runPropertySeen($whole),
            runPropertyTellsSteps($provider) && array_map(runPropertyNumbers(...), array_column($whole['steps'], 'usage')) !== array_map(runPropertyNumbers(...), array_column($replies, 'usage')) => 'the steps do not hold what the server sent for each; '.runPropertySeen($whole),
            default => null,
        };
    });
})->with(runPropertyProviders(array_values(array_diff(FakeProvider::ALL, ['replicate']))));

it('reports no count the server left out, and a reported nought as nought', function (string $provider): void {
    runProperty('left out', $provider, fn (): array => ['way' => runPropertyPick(['text', 'stream']), 'last' => runPropertyReply($provider, 'text')], function (array $case) use ($provider): ?string {
        $run = FakeProvider::run($provider, $case['way'], fn (): array => $case['last'], 1, withTools: false);

        if (runPropertyIsOpen('nought', $provider) && runPropertyNumbers($run['usage']) === runPropertyNumbers($case['last']['usage'])) {
            return null;
        }

        return $run['usage'] === $case['last']['usage'] ? null : 'the server sent '.json_encode($case['last']['usage']).'; '.runPropertySeen($run);
    });
})->with(runPropertyProviders(array_values(array_diff(FakeProvider::ALL, ['replicate']))));

/** Gemini and Ollama send calls without an id, and each run makes its own. */
function runPropertyWithoutMadeIds(array $run): array
{
    $ids = [];

    foreach ($run['steps'] as $at => $step) {
        foreach ($step['calls'] as $number => $call) {
            $ids[$call['id']] = 'id'.count($ids);
            $run['steps'][$at]['calls'][$number]['id'] = $ids[$call['id']];
        }
    }

    $run['bodies'] = array_map(fn (string $body): string => strtr($body, $ids), $run['bodies']);

    return $run;
}

it('reports the counts of a stream that is refused', function (string $provider): void {
    runProperty('refused', $provider, fn (): array => [
        ...runPropertyUsageCase($provider),
        // How the last reply goes wrong: an error behind the counts, a call whose pieces do not belong together, or an end that is missing.
        'how' => runPropertyPick(['error', 'error', ...(in_array($provider, ['anthropic', 'gemini', 'vertex', 'ollama', 'openai', 'perplexity'], true) ? [] : ['piece', 'late id']), 'cut off']),
    ], function (array $case) use ($provider): ?string {
        $replies = runPropertyEnds([...$case['script'], $case['last']]);
        $at = count($replies) - 1;
        $frames = FakeProvider::frames($provider, $case['last']);
        $counts = array_keys(array_filter($frames, fn (string $frame): bool => preg_match('/"(usage|usageMetadata|prompt_eval_count)":[{\d]/', $frame) === 1));
        $behind = end($counts);
        $usage = $case['last']['usage'];
        $error = ['code' => 'c1', 'message' => 'Down', 'type' => 'server_error'];

        if (in_array($case['how'], ['piece', 'late id'], true)) {
            $pieces = $case['how'] === 'piece'
                ? [['index' => 7, 'function' => ['arguments' => '{}']]]
                : [['index' => 0, 'id' => null, 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{}']], ['index' => 0, 'id' => 'late00001', 'function' => ['arguments' => '']]];
            $body = '';

            foreach ($pieces as $number => $piece) {
                $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => [$piece]];
                // The counts stand on the first of them.
                $counted = $number === 0 ? ['usage' => FakeProvider::usage($provider, $usage)] : [];
                $body .= 'data: '.FakeProvider::json($provider === 'qwen'
                    ? ['request_id' => 'r', 'output' => ['choices' => [['message' => $message, 'finish_reason' => 'null']]], ...$counted]
                    : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $message, 'finish_reason' => null]], ...$counted])."\n\n";
            }
        } elseif ($case['how'] === 'cut off') {
            $body = implode('', array_slice($frames, 0, $behind + 1));
        } else {
            $body = implode('', [...array_slice($frames, 0, $behind + 1), ...FakeProvider::frames($provider, [...$case['last'], 'error' => $provider === 'ollama' ? 'Down' : $error, 'at' => 'alone'])]);
        }

        $run = FakeProvider::run($provider, 'stream', fn (int $number): array|string => $number === $at ? $body : $replies[$number], 5);
        $seen = runPropertySeen($run);

        if (count($run['bodies']) !== $at + 1) {
            return "the refused reply was not the last one; {$seen}";
        }

        if ($run['thrown'] === null && $run['errors'] === [] && $run['finish'] !== 'Error') {
            // Nothing was refused, so the counts are those of a good stream.
            return runPropertyNumbers($run['usage']) === runPropertyNumbers(runPropertySum(array_column($replies, 'usage'))) ? null : "a stream that was not refused lost its counts; {$seen}";
        }

        foreach (array_slice($replies, 0, $at) as $number => $reply) {
            if (runPropertyTellsSteps($provider) && runPropertyNumbers($run['steps'][$number]['usage']) !== runPropertyNumbers($reply['usage'])) {
                return "the counts of step {$number} are not what the server sent; {$seen}";
            }
        }

        $told = [$run['steps'][$at]['usage'] ?? null, ...array_map(fn (object $failure): ?array => $failure->stepIndex === $at ? FakeProvider::counts($failure->usage) : null, $run['failure'])];

        return in_array(runPropertyNumbers($usage), array_map(runPropertyNumbers(...), $told), true) ? null : 'the refused stream had reported '.json_encode($usage).'; '.$seen.'; failure usage '.json_encode($run['failure']);
    });
})->with(runPropertyProviders(array_values(array_diff(FakeProvider::ALL, ['replicate']))));

/** What the blocks read as: the document, or the error. */
function runPropertyBlocks(array $blocks): array
{
    config()->set('prism.providers.anthropic.api_key', 'k');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response([
        'id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        'content' => array_map(fn (?string $text): array => $text === null ? ['type' => 'thinking', 'thinking' => '{"a":"thought"}', 'signature' => 's'] : ['type' => 'text', 'text' => $text], $blocks),
    ])])->preventStrayRequests();

    try {
        return ['document' => Prism::structured()->using('anthropic', 'm')->withPrompt('go')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured()->structured];
    } catch (Throwable $failure) {
        return ['error' => $failure::class];
    }
}

function runPropertyDocument(): string
{
    $document = ['a' => runPropertyLetters(8)];

    if (runPropertyChance(2)) {
        $document['list'] = array_map(fn (): string => runPropertyLetters(3), range(1, mt_rand(1, 3)));
    }

    if (runPropertyChance(3)) {
        $document['inner'] = ['a' => runPropertyLetters(3), 'n' => mt_rand(0, 99)];
    }

    return json_encode($document, runPropertyPick([0, JSON_UNESCAPED_UNICODE, JSON_PRETTY_PRINT, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE]));
}

/** A text in this many parts, each cut anywhere between two characters. */
function runPropertyParts(string $text, int $parts): array
{
    $letters = mb_str_split($text);
    $cuts = array_map(fn (): int => mt_rand(0, count($letters)), range(2, max(2, $parts)));
    $cuts = [0, ...$cuts, count($letters)];
    sort($cuts);

    return array_map(fn (int $at): string => implode('', array_slice($letters, $cuts[$at], $cuts[$at + 1] - $cuts[$at])), range(0, count($cuts) - 2));
}

it('reads a document that Anthropic splits over text blocks as in one block', function (): void {
    runProperty('split', 'anthropic', function (): array {
        $text = runPropertyDocument();
        $blocks = [];

        foreach (runPropertyParts($text, mt_rand(2, 5)) as $part) {
            $blocks = [...$blocks, $part, ...(runPropertyChance(3) ? [null] : [])];
        }

        return ['document' => $text, 'blocks' => $blocks];
    }, function (array $case): ?string {
        if (implode('', $case['blocks']) !== $case['document']) {
            return null;
        }

        [$one, $split] = [runPropertyBlocks([$case['document']]), runPropertyBlocks($case['blocks'])];

        return $one === ['document' => json_decode($case['document'], true)] && $split === $one ? null : 'in one block '.json_encode($one).', split '.json_encode($split);
    }, 60);
})->with(runPropertyProviders(['anthropic']));

it('returns no document that is in none of the text blocks of Anthropic or their join', function (): void {
    runProperty('blocks', 'anthropic', fn (): array => ['blocks' => array_map(fn (): ?string => match (mt_rand(0, 7)) {
        0 => null,
        1 => '',
        2 => runPropertyPick(['Let me look. ', ' Done.', 'The page said: ', "\n", '5', 'null', '[]', '{}', '"a"', '```', '{', '}']),
        3, 4 => runPropertyPick(runPropertyParts(runPropertyDocument(), 2)),
        5 => runPropertyLetters(5),
        default => runPropertyDocument(),
    }, range(1, mt_rand(1, 5)))], function (array $case): ?string {
        $read = runPropertyBlocks($case['blocks']);
        $texts = array_filter([...$case['blocks'], implode('', $case['blocks'])], is_string(...));
        $documents = array_map(fn (string $text): mixed => json_decode(trim($text), true), $texts);

        return isset($read['error']) || in_array($read['document'], $documents, true) ? null : 'read '.json_encode($read['document']);
    }, 120);
})->with(runPropertyProviders(['anthropic']));

/**
 * Pairs the results of a request with its calls as the API does: by the id, and
 * without one by the name and the order. Null when each result is that of its call.
 *
 * @param  array<string, mixed>  $body
 */
function runPropertyGeminiPairs(array $body, string $provider): ?string
{
    $open = [];
    $paired = 0;

    foreach ($body['contents'] as $content) {
        $calls = array_column($content['parts'], 'functionCall');
        $open = $calls === [] ? $open : $calls;

        foreach (array_column($content['parts'], 'functionResponse') as $response) {
            if ($provider === 'vertex' && isset($response['id'])) {
                return 'Vertex takes no id: '.json_encode($response);
            }

            $fits = array_keys(array_filter($open, fn (array $call): bool => isset($response['id']) ? ($call['id'] ?? null) === $response['id'] : ! isset($call['id']) && $call['name'] === $response['name']));

            if ($fits === [] || (isset($response['id']) && count($fits) > 1)) {
                return 'this result fits '.count($fits).' calls: '.json_encode($response).' of '.json_encode($open);
            }

            $call = $open[$fits[0]];
            unset($open[$fits[0]]);
            $paired++;

            if ($call['name'] !== $response['name'] || ! str_contains((string) json_encode($response), FakeProvider::result($call['args']['q']))) {
                return 'this is the result of another call: '.json_encode([$call, $response]);
            }
        }

        if ($calls === [] && $open !== []) {
            return 'these calls have no result: '.json_encode($open);
        }
    }

    return null;
}

/** @return list<?string> */
function runPropertyGeminiIds(int $number, bool $stored): array
{
    $kind = runPropertyPick(['own', 'own', 'own', 'some', 'same', 'odd']);
    $own = fn (int $at): string => runPropertyPick(['abc', 'call-', "\u{6F22}", '0', 'x y', 'a"b\\', '{}']).$at;

    return array_map(fn (int $at): ?string => match ($kind) {
        'own' => $own($at),
        'some' => runPropertyChance(2) ? $own($at) : null,
        'same' => 'same',
        default => runPropertyPick(['', 'look', 'find', '0', 'gm_1', ...($stored ? ["\xB1", "a\xFF{$at}", "\xC3", 'gm_01KB5V7ZQ8N4XJ2M6T9WCRDFGH'] : [null])]),
    }, range(1, $number));
}

/** Whether each call has an id of its own that JSON can hold and that is not one Prism would make. */
function runPropertyOwnIds(array $ids): bool
{
    return array_filter($ids, fn (?string $id): bool => in_array($id, [null, '', 'look', 'find'], true) || ! mb_check_encoding($id, 'UTF-8') || str_starts_with($id, 'gm_')) === [] && count(array_unique($ids)) === count($ids);
}

it('sends each result to Gemini with the id of its own call', function (string $provider): void {
    runProperty('ids', $provider, function () use ($provider): array {
        $number = 0;

        return ['way' => runPropertyPick(FakeProvider::TOOLS[$provider]), 'script' => array_map(function () use (&$number): array {
            return array_map(function (?string $id) use (&$number): array {
                $number++;

                return ['id' => $id, 'name' => runPropertyPick(['look', 'look', 'find']), 'args' => ['q' => "c{$number}"]];
            }, runPropertyGeminiIds(mt_rand(1, 4), false));
        }, range(1, mt_rand(1, 3)))];
    }, function (array $case) use ($provider): ?string {
        $replies = array_map(fn (array $calls): array => FakeProvider::reply('', ['calls' => $calls, 'end' => 'calls']), $case['script']);
        $run = FakeProvider::run($provider, $case['way'], fn (int $at): array => $replies[$at] ?? FakeProvider::reply('{"a":"done"}'), 6);

        if ($run['thrown'] !== null || count($run['bodies']) !== count($replies) + 1) {
            return 'the run did not reach its end; '.runPropertySeen($run);
        }

        $body = json_decode(end($run['bodies']), true);
        $parts = array_merge(...array_column($body['contents'], 'parts'));
        $sent = array_values(array_column($parts, 'functionResponse'));
        $at = 0;

        foreach ($case['script'] as $calls) {
            foreach ($calls as $call) {
                // With an id of their own each, the results have to carry them.
                if ($provider === 'gemini' && runPropertyOwnIds(array_column(array_merge(...$case['script']), 'id')) && ($sent[$at]['id'] ?? null) !== $call['id']) {
                    return "the result of {$call['id']} went out as ".json_encode($sent[$at] ?? null);
                }

                $at++;
            }
        }

        return runPropertyGeminiPairs($body, $provider);
    }, 30);
})->with(runPropertyProviders(['gemini', 'vertex']));

it('sends the results of a stored conversation to Gemini with the ids of their calls', function (string $provider): void {
    runProperty('stored ids', $provider, function () use ($provider): array {
        $number = 0;
        $steps = array_map(function () use (&$number): array {
            $ids = runPropertyGeminiIds(mt_rand(1, 4), true);
            $order = range(0, count($ids) - 1);

            // The results are stored in any order when each has an id of its own.
            if (count(array_unique($ids)) === count($ids)) {
                shuffle($order);
            }

            return ['order' => $order, 'calls' => array_map(function (?string $id) use (&$number): array {
                $number++;

                return ['id' => base64_encode((string) $id), 'name' => runPropertyPick(['look', 'look', 'find']), 'args' => ['q' => "c{$number}"]];
            }, $ids)];
        }, range(1, mt_rand(1, 3)));

        return ['way' => runPropertyPick(FakeProvider::TOOLS[$provider]), 'steps' => $steps];
    }, function (array $case) use ($provider): ?string {
        $messages = [new UserMessage('go')];

        foreach ($case['steps'] as $step) {
            $calls = array_map(fn (array $call): ToolCall => new ToolCall(base64_decode((string) $call['id']), $call['name'], $call['args']), $step['calls']);
            $messages[] = new AssistantMessage('', $calls);
            $messages[] = new ToolResultMessage(array_map(fn (int $at): ToolResult => new ToolResult($calls[$at]->id, $calls[$at]->name, $calls[$at]->arguments(), FakeProvider::result($calls[$at]->arguments()['q'])), $step['order']));
        }

        $run = FakeProvider::run($provider, $case['way'], fn (): array => FakeProvider::reply('{"a":"done"}'), 2, $messages);

        return $run['thrown'] !== null ? 'the conversation was refused; '.runPropertySeen($run) : runPropertyGeminiPairs(json_decode($run['bodies'][0], true), $provider);
    }, 30);
})->with(runPropertyProviders(['gemini', 'vertex']));

it('reads a reply the same whole and as a stream', function (string $provider): void {
    runProperty('ways', $provider, function () use ($provider): array {
        $case = runPropertyUsageCase($provider);
        $end = runPropertyPick(['stop', 'stop', 'length', 'filter', ...(isset(FakeProvider::TOOLS[$provider]) ? ['calls'] : [])]);
        $end = in_array($provider, ['perplexity', 'replicate'], true) ? 'stop' : $end;

        return [...$case, 'maxSteps' => mt_rand(1, 4), 'last' => [...$case['last'], 'end' => $end, 'calls' => $end === 'calls' ? [runPropertyCall(99)] : []]];
    }, function (array $case) use ($provider): ?string {
        $replies = runPropertyEnds([...$case['script'], $case['last']]);
        $runs = [];

        foreach (['text', 'stream'] as $way) {
            $run = FakeProvider::run($provider, $way, fn (int $at): array => $replies[$provider === 'replicate' ? 0 : $at] ?? FakeProvider::reply('done.'), $case['maxSteps']);
            $run = runPropertyWithoutMadeIds($run);

            if (! runPropertyTellsSteps($provider)) {
                // A stream without steps hands over the text of all of them in one.
                $run['text'] = implode('', array_column($run['steps'], 'text'));
            }

            // A step of a stream does not always say how it ended; the end of the stream does.
            foreach ($run['steps'] as $at => $step) {
                unset($run['steps'][$at]['finish']);
                $run['steps'][$at]['usage'] = runPropertyNumbers($step['usage']);
            }

            // Perplexity keeps no steps of a whole reply.
            $steps = $provider === 'perplexity' || ! runPropertyTellsSteps($provider) ? [] : $run['steps'];

            $runs[$way] = ['failed' => $run['thrown'] !== null || $run['errors'] !== [], 'requests' => count($run['bodies']), 'ran' => $run['ran'], 'finish' => $run['finish'], 'usage' => runPropertyNumbers($run['usage']), 'text' => $run['text'], 'steps' => $steps];

            if ($runs[$way]['failed']) {
                // Only whether it failed, and what ran, can be compared then.
                $runs[$way] = ['failed' => true, 'requests' => count($run['bodies']), 'ran' => $run['ran'], 'thrown' => $run['thrown']];
            }
        }

        $end = end($replies)['end'];

        if (isset($runs['text']['thrown']) && ! $runs['stream']['failed'] && in_array($end, ['length', 'filter'], true) && runPropertyIsOpen("throws at {$end}", $provider)
            && $runs['stream']['finish'] === ['length' => 'Length', 'filter' => 'ContentFilter'][$end] && $runs['stream']['requests'] === $runs['text']['requests'] && $runs['stream']['ran'] === $runs['text']['ran']) {
            return null;
        }

        if (runPropertyIsOpen('stop behind calls', $provider) && [$runs['text']['finish'] ?? null, $runs['stream']['finish'] ?? null] === ['ToolCalls', 'Stop'] && count($runs['stream']['steps']) === $case['maxSteps'] && end($runs['stream']['steps'])['calls'] !== []) {
            $runs['stream']['finish'] = 'ToolCalls';
        }

        if (runPropertyIsOpen('whole without counts', $provider) && array_filter($runs['text']['usage'] ?? []) === []) {
            $runs['text']['usage'] = $runs['stream']['usage'];
        }

        // The stream of Replicate asks for the prediction once more.
        if ($provider === 'replicate') {
            $runs['stream']['requests'] = $runs['text']['requests'];
        }

        if ($runs['text'] === $runs['stream'] || ($runs['text']['failed'] && $runs['stream']['failed'] && $runs['text']['ran'] === $runs['stream']['ran'])) {
            return null;
        }

        return 'whole '.json_encode($runs['text'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR).' and as a stream '.json_encode($runs['stream'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
})->with('providers that answer');

/** Values of an error field that say nothing. */
function runPropertyHollow(string $provider): mixed
{
    return match ($provider) {
        // Qwen names an error with two texts at the top of the body.
        'qwen' => runPropertyPick([[], ['code' => '', 'message' => ''], ['code' => null, 'message' => ''], ['code' => '', 'message' => null]]),
        default => runPropertyPick([[], (object) [], ['message' => ''], ['message' => null, 'code' => null], ['message' => ' ', 'type' => ''], ['message' => '', 'code' => null, 'details' => []], ' ']),
    };
}

it('takes an error without a reason for no answer when nothing else came', function (string $provider): void {
    runProperty('hollow', $provider, fn (): array => ['way' => runPropertyPick(runPropertyWays($provider)), 'error' => $provider !== 'qwen' && runPropertyChance(8) ? true : runPropertyHollow($provider), 'around' => runPropertyPick(['nothing', 'no field', 'an empty field']), 'done' => runPropertyChance(2)], function (array $case) use ($provider): ?string {
        $body = $case['around'] === 'nothing'
            ? FakeProvider::whole($provider, FakeProvider::reply('', ['error' => $case['error'], 'at' => 'alone']))
            : FakeProvider::hollow($provider, $case['error'], $case['around'] === 'an empty field');

        if ($case['way'] === 'stream' && $provider !== 'replicate') {
            // These have an event of their own for it.
            $events = in_array($provider, ['anthropic', 'openai', 'perplexity'], true);
            $chat = ! $events && ! in_array($provider, ['gemini', 'vertex', 'ollama', 'qwen'], true);
            $body = match (true) {
                $events => ($case['around'] === 'nothing' || $provider === 'perplexity' ? '' : FakeProvider::frames($provider, FakeProvider::reply(''))[0]).FakeProvider::errorFrame($provider, $case['error']),
                $provider === 'ollama' => $body."\n",
                default => "data: {$body}\n\n",
            }.($chat && $case['done'] ? "data: [DONE]\n\n" : '');
        }

        $run = FakeProvider::run($provider, $case['way'], fn (): string => $body, 1, withTools: false);

        return $run['thrown'] !== null || $run['errors'] !== [] || $run['finish'] === 'Error' ? null : 'an error is all that came, and it is an answer; '.runPropertySeen($run);
    });
})->with('providers that answer');

it('reads a reply the same with and without an error field that gives no reason', function (string $provider): void {
    runProperty('beside', $provider, function () use ($provider): array {
        $tools = FakeProvider::TOOLS[$provider] ?? [];
        $way = runPropertyPick(runPropertyWays($provider));
        $calls = in_array($way, $tools, true) && runPropertyChance(2) ? [runPropertyCall(1, ['look', 'find', 'pay'])] : [];

        return ['way' => $way, 'last' => runPropertyReply($provider, $way, ['calls' => $calls, 'end' => $calls === [] ? 'stop' : 'calls', ...($calls !== [] && runPropertyChance(2) ? ['text' => ''] : [])]), 'error' => runPropertyHollow($provider), 'where' => runPropertyPick(['each', 'one', 'own']), 'at' => mt_rand(0, 99), 'open' => runPropertyChance(4)];
    }, function (array $case) use ($provider): ?string {
        if ($case['way'] === 'structured' && $case['last']['calls'] === [] && ! is_array(json_decode((string) $case['last']['text'], true))) {
            return null;
        }

        $stream = $case['way'] === 'stream' && $provider !== 'replicate';
        $events = in_array($provider, ['anthropic', 'openai', 'perplexity'], true);

        // An event that is an error is one; only a field can stand beside an answer.
        if ($stream && $provider === 'anthropic') {
            return null;
        }

        $with = [...$case['last'], 'error' => $case['error']];
        $without = $case['last'];

        if ($stream) {
            $frames = FakeProvider::frames($provider, $case['last']);

            // Some servers say only with `[DONE]` that a reply is whole, and never why it ended. Azure is not read so.
            if ($case['open'] && ! str_starts_with($provider, 'azure') && $case['last']['calls'] === [] && end($frames) === "data: [DONE]\n\n") {
                $frames = str_replace('"finish_reason":"stop"', '"finish_reason":null', $frames);
            }

            $without = implode('', $frames);
            $at = $case['at'] % count($frames);

            if ($case['where'] === 'own' && ! $events) {
                $own = FakeProvider::frames($provider, FakeProvider::reply('', ['error' => $case['error'], 'at' => 'alone']));
                array_splice($frames, $at, 0, $own);
            } else {
                foreach ($frames as $number => $frame) {
                    $frames[$number] = $case['where'] === 'one' && $number !== $at ? $frame : FakeProvider::withField($provider, $frame, $case['error']);
                }
            }

            $with = implode('', $frames);
        }

        $runs = array_map(fn (array|string $reply): array => runPropertyWithoutMadeIds(array_diff_key(FakeProvider::run($provider, $case['way'], fn (int $at): array|string => $at === 0 ? $reply : FakeProvider::reply('{"a":"done"}'), 3), ['messages' => 1, 'failure' => 1])), [$without, $with]);

        return match (true) {
            $runs[0]['thrown'] !== null || $runs[0]['errors'] !== [] => 'a good run ends with an error; '.runPropertySeen($runs[0]),
            $runs[0] !== $runs[1] => 'without the field '.runPropertySeen($runs[0]).' and with it '.runPropertySeen($runs[1]),
            default => null,
        };
    });
})->with('providers that answer');

it('runs the calls of a stream that breaks off once when they were complete, and else none', function (string $provider): void {
    runProperty('broken off', $provider, fn (): array => [
        'last' => runPropertyReply($provider, 'stream', ['calls' => array_map(fn (int $at): array => runPropertyCall($at, ['look', 'find']), range(1, mt_rand(1, 3))), 'end' => 'calls', ...(runPropertyChance(2) ? ['text' => ''] : [])]),
        'complete' => runPropertyChance(2),
        'at' => mt_rand(0, 99),
        // It ends, a read fails, it is silent, it ends inside a line, or a line is no JSON and more follows or not.
        'how' => runPropertyPick(['cut', 'fail', 'silent', 'part', 'unreadable', 'unreadable, and more']),
        'inside' => mt_rand(1, 99),
    ], function (array $case) use ($provider): ?string {
        if ($case['last']['calls'] === []) {
            return null;
        }

        $frames = FakeProvider::frames($provider, $case['last']);
        $end = array_key_first(array_filter($frames, fn (string $frame): bool => FakeProvider::endsReply($provider, $frame)));
        // So many frames arrive whole.
        $whole = $case['complete'] ? $end + 1 + $case['at'] % (count($frames) - $end) : $case['at'] % ($end + 1);
        $next = $frames[$whole] ?? $frames[0];
        // A part of a frame that breaks off inside its JSON.
        $start = (int) strpos($next, '{') + 1;
        $part = str_contains($next, '{') ? substr($next, 0, $start + (int) floor((strlen(rtrim($next)) - $start - 1) * $case['inside'] / 100)) : '';
        $body = implode('', array_slice($frames, 0, $whole)).match ($case['how']) {
            'part' => $part,
            'unreadable', 'unreadable, and more' => $part === '' ? "data: {\n\n" : "{$part}\n\n",
            default => '',
        }.($case['how'] === 'unreadable, and more' ? implode('', array_slice($frames, $whole)) : '');
        $how = in_array($case['how'], ['fail', 'silent'], true) ? $case['how'] : 'cut';

        $run = FakeProvider::run($provider, 'stream', function (int $at, array $sent) use ($provider, $body, $how): mixed {
            return match (true) {
                $at === 0 => FakeProvider::breakingOff($body, $how),
                // Azure asks once more, and not for a stream, when a stream brought nothing.
                ($sent['stream'] ?? null) !== true && str_starts_with($provider, 'azure') => FakeProvider::whole($provider, FakeProvider::reply('done.')),
                default => FakeProvider::reply('done.'),
            };
        }, 2);

        if (! $case['complete'] && str_starts_with($provider, 'azure') && count($run['bodies']) === 2 && $run['ran'] === [] && $run['text'] === 'done.') {
            return null;
        }

        $told = $run['thrown'] !== null || $run['errors'] !== [] || $run['finish'] === 'Error';

        // These run no call of such a stream, and say that it broke off.
        if ($case['complete'] && in_array($provider, ['anthropic', 'deepseek', 'gemini', 'groq', 'mistral', 'openai', 'openrouter', 'xai', 'z'], true) && $told && $run['ran'] === [] && count($run['bodies']) === 1) {
            return null;
        }

        $sent = $case['complete'] ? array_map(fn (array $call): array => [$call['name'], $call['args']], $case['last']['calls']) : [];

        return match (true) {
            runPropertySorted($run['ran']) !== runPropertySorted($sent) => ($case['complete'] ? 'the calls were complete, and not each ran once; ' : 'the calls were not complete, and this ran; ').runPropertySeen($run),
            count($run['bodies']) !== ($case['complete'] ? 2 : 1) => 'this many requests were sent: '.runPropertySeen($run),
            ! $case['complete'] && ! $told => 'nobody is told that the stream broke off; '.runPropertySeen($run),
            default => null,
        };
    });
})->with('providers that run tools');

it('runs no call when the app stops a stream, and lets its exception out', function (string $provider): void {
    runProperty('stopped', $provider, fn (): array => [
        'last' => runPropertyReply($provider, 'stream', ['calls' => array_map(fn (int $at): array => runPropertyCall($at, ['look', 'find']), range(1, mt_rand(1, 3))), 'end' => 'calls', ...(runPropertyChance(2) ? ['text' => ''] : [])]),
        'complete' => ! runPropertyChance(4),
        'at' => mt_rand(0, 99),
        'class' => runPropertyPick([RuntimeException::class, ErrorException::class, JsonException::class]),
        'says' => runPropertyPick(['stop', '', 'Syntax error', 'stop: Unable to read from stream', 'The user left']),
    ], function (array $case) use ($provider): ?string {
        if ($case['last']['calls'] === []) {
            return null;
        }

        $frames = FakeProvider::frames($provider, $case['last']);
        $end = array_key_first(array_filter($frames, fn (string $frame): bool => FakeProvider::endsReply($provider, $frame)));
        $whole = $case['complete'] ? $end + 1 + $case['at'] % (count($frames) - $end) : $case['at'] % ($end + 1);
        $stopped = false;
        // What a callback of the app throws while the body is read, such as one that is told of the progress.
        $stop = function () use (&$stopped, $case): never {
            $stopped = true;

            throw new $case['class']($case['says']);
        };
        $run = FakeProvider::run($provider, 'stream', fn (int $at): mixed => $at === 0 ? FakeProvider::breakingOff(implode('', array_slice($frames, 0, $whole)), 'stop', $stop) : FakeProvider::reply('done.'), 2);

        // Nobody read on behind the end, so the app was not asked and the run is a good one.
        if (! $stopped) {
            return runPropertySorted($run['ran']) === runPropertySorted(array_map(fn (array $call): array => [$call['name'], $call['args']], $case['last']['calls'])) ? null : 'nobody stopped it, and not each call ran once; '.runPropertySeen($run);
        }

        return match (true) {
            $run['ran'] !== [] => 'the app stopped it, and this ran; '.runPropertySeen($run),
            count($run['bodies']) !== 1 => 'the app stopped it, and another request was sent; '.runPropertySeen($run),
            $run['thrown'] !== "{$case['class']}: {$case['says']}" => 'the exception of the app did not come out; '.runPropertySeen($run),
            default => null,
        };
    });
})->with('providers that run tools');

it('tells an error event of OpenAI the same in both of its shapes', function (): void {
    runProperty('shapes', 'openai', function (): array {
        $calls = runPropertyChance(2) ? [runPropertyCall(1, ['look', 'find'])] : [];

        return [
            'last' => runPropertyReply('openai', 'stream', ['calls' => $calls, 'end' => $calls === [] ? 'stop' : 'calls']),
            'at' => mt_rand(0, 99),
            'code' => runPropertyPick(['rate_limit_exceeded', 'server_error', 'invalid_prompt', 'ERR', null]),
            'message' => runPropertyPick([null, '', 'E'.runPropertyLetters(8), 'E'.runPropertyLetters(8)]),
            'param' => runPropertyPick([null, 'input']),
        ];
    }, function (array $case): ?string {
        $frames = FakeProvider::frames('openai', $case['last']);
        $at = $case['at'] % (count($frames) + 1);
        $error = ['code' => $case['code'], 'message' => $case['message'], 'param' => $case['param']];
        $runs = [];

        foreach (['flat' => $error, 'nested' => ['error' => $error]] as $shape => $fields) {
            $event = "event: error\ndata: ".FakeProvider::json(['type' => 'error', ...$fields, 'sequence_number' => $at])."\n\n";
            $body = implode('', [...array_slice($frames, 0, $at), $event, ...array_slice($frames, $at)]);
            $run = $runs[$shape] = array_diff_key(FakeProvider::run('openai', 'stream', fn (int $number): array|string => $number === 0 ? $body : FakeProvider::reply('done.'), 2), ['messages' => 1, 'failure' => 1]);
            $told = implode(' ', [$run['thrown'], ...$run['errors']]);
            $wrong = match (true) {
                trim($told) === '' => 'is not told',
                str_contains($told, 'PrismRateLimitedException') !== ($case['code'] === 'rate_limit_exceeded') => 'is a rate limit and not told as one, or the other way round',
                $case['code'] === 'rate_limit_exceeded' => null,
                ! str_contains($told, (string) $case['code']) || ! str_contains($told, (string) $case['message']) => 'is told without what it says',
                // All that arrived before it is no whole reply.
                $at < count($frames) && $run['ran'] !== [] => 'is told, and a call ran',
                default => null,
            };

            if ($wrong !== null) {
                return "the {$shape} error {$wrong}; ".runPropertySeen($run);
            }
        }

        return $runs['flat'] === $runs['nested'] ? null : 'flat '.runPropertySeen($runs['flat']).' and nested '.runPropertySeen($runs['nested']);
    }, 30);
})->with(runPropertyProviders(['openai']));

/**
 * The requests that hold a name or an id, by provider: how its address starts
 * and ends, its query, whether the name is one segment, and the address of a
 * request that goes before it. Without an end the name belongs into the body,
 * and only the start is asked for. The addresses are those of the API
 * reference of each provider.
 */
function runPropertyAddresses(string $provider): array
{
    $chat = match ($provider) {
        'anthropic' => 'https://api.anthropic.com/v1/messages',
        'azure v1' => 'https://example.openai.azure.com/openai/v1/chat/completions',
        'deepseek' => 'https://api.deepseek.com/v1/chat/completions',
        'groq' => 'https://api.groq.com/openai/v1/chat/completions',
        'mistral' => 'https://api.mistral.ai/v1/chat/completions',
        'ollama' => 'http://localhost:11434/api/chat',
        'openai' => 'https://api.openai.com/v1/responses',
        'openai chat' => 'https://api.openai.com/v1/chat/completions',
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
        'perplexity' => 'https://api.perplexity.ai/v1/',
        'qwen' => 'https://dashscope-intl.aliyuncs.com/api/v1/services/aigc/',
        'replicate' => 'https://api.replicate.com/v1/predictions',
        'requesty' => 'https://router.requesty.ai/v1/chat/completions',
        'xai' => 'https://api.x.ai/v1/',
        'z' => 'https://z.example.test/chat/completions',
        default => '',
    };
    $ways = fn (string $start): array => ['text' => [$start], 'stream' => [$start], 'structured' => [$start]];
    $gemini = 'https://generativelanguage.googleapis.com/v1beta/models/';
    $vertex = 'https://us-central1-aiplatform.googleapis.com/v1/projects/p/locations/us-central1/publishers/google/models/';
    $project = ['https://us-central1-aiplatform.googleapis.com/v1/projects/', '/locations/us-central1/publishers/google/models/m'];
    $azure = 'https://example.openai.azure.com/openai/deployments/';
    $version = '?api-version=2024-10-21';

    return match ($provider) {
        'gemini' => [
            'text' => [$gemini, ':generateContent', '', false], 'structured' => [$gemini, ':generateContent', '', false], 'stream' => [$gemini, ':streamGenerateContent', '?alt=sse', false],
            'embeddings' => [$gemini, ':embedContent', '', false], 'two embeddings' => [$gemini, ':batchEmbedContents', '', false],
            'image' => [$gemini, '/:(predict|generateContent)$/', '', false], 'speech' => [$gemini, ':generateContent', '', false],
            'text with a cached start' => [$gemini, ':generateContent', '', false, 'https://generativelanguage.googleapis.com/v1beta/cachedContents'],
        ],
        'vertex' => [
            'text' => [$vertex, ':generateContent', '', false], 'structured' => [$vertex, ':generateContent', '', false], 'stream' => [$vertex, ':streamGenerateContent', '?alt=sse', false], 'embeddings' => [$vertex, ':predict', '', false],
            'text with a cached start' => [$vertex, ':generateContent', '', false, 'https://us-central1-aiplatform.googleapis.com/v1/projects/p/locations/us-central1/cachedContents'],
            'text of a project' => [$project[0], "{$project[1]}:generateContent", '', true], 'structured of a project' => [$project[0], "{$project[1]}:generateContent", '', true], 'stream of a project' => [$project[0], "{$project[1]}:streamGenerateContent", '?alt=sse', true], 'embeddings of a project' => [$project[0], "{$project[1]}:predict", '', true],
            // The region stands in the host too, so runPropertyOtherRegion() looks at these.
            'text of a region' => [], 'structured of a region' => [], 'stream of a region' => [], 'embeddings of a region' => [],
        ],
        // Some models have the v1 address, where the name stands in the body.
        'azure' => array_merge(...array_map(fn (string $by): array => array_map(fn (string $end): array => [$azure, $end, $version, false, "https://example.openai.azure.com/openai/v1{$end}"], [
            "text by {$by}" => '/chat/completions', "structured by {$by}" => '/chat/completions', "stream by {$by}" => '/chat/completions', "embeddings by {$by}" => '/embeddings', "image by {$by}" => '/images/generations',
        ]), ['model', 'deployment'])),
        'azure v1' => [...$ways($chat), 'embeddings' => ['https://example.openai.azure.com/openai/v1/embeddings'], 'image' => ['https://example.openai.azure.com/openai/v1/images/generations']],
        'elevenlabs' => ['speech by voice' => ['https://api.elevenlabs.io/v1/text-to-speech/', '', '', true]],
        'voyageai' => ['embeddings' => ['https://api.voyageai.com/v1/embeddings']],
        'anthropic' => [
            ...$ways($chat),
            'batch' => ["{$chat}/batches/", '', '', true], 'cancel batch' => ["{$chat}/batches/", '/cancel', '', true], 'batch results' => ["{$chat}/batches/", '/results', '', true],
            'file' => ['https://api.anthropic.com/v1/files/', '', '', true], 'delete file' => ['https://api.anthropic.com/v1/files/', '', '', true], 'download file' => ['https://api.anthropic.com/v1/files/', '/content', '', true],
        ],
        'openai' => [
            ...$ways($chat),
            'batch' => ['https://api.openai.com/v1/batches/', '', '', true], 'cancel batch' => ['https://api.openai.com/v1/batches/', '/cancel', '', true],
            // The file the batch names.
            'batch results' => ['https://api.openai.com/v1/files/', '/content', '', true, 'https://api.openai.com/v1/batches/b'],
            'file' => ['https://api.openai.com/v1/files/', '', '', true], 'delete file' => ['https://api.openai.com/v1/files/', '', '', true], 'download file' => ['https://api.openai.com/v1/files/', '/content', '', true],
            'embeddings' => ['https://api.openai.com/v1/embeddings'], 'image' => ['https://api.openai.com/v1/images/generations'], 'speech' => ['https://api.openai.com/v1/audio/speech'], 'speech by voice' => ['https://api.openai.com/v1/audio/speech'],
        ],
        // The id is that of the prediction the provider made.
        'replicate' => [...$ways($chat), 'text by prediction' => ["{$chat}/", '', '', true, $chat], 'stream by prediction' => ["{$chat}/", '', '', true, $chat], 'image by prediction' => ["{$chat}/", '', '', true, $chat]],
        'mistral' => [...$ways($chat), 'embeddings' => ['https://api.mistral.ai/v1/embeddings']],
        'ollama' => [...$ways($chat), 'embeddings' => ['http://localhost:11434/api/embed']],
        'groq' => [...$ways($chat), 'speech' => ['https://api.groq.com/openai/v1/audio/speech'], 'speech by voice' => ['https://api.groq.com/openai/v1/audio/speech']],
        'openrouter' => [...$ways($chat), 'embeddings' => ['https://openrouter.ai/api/v1/embeddings']],
        'requesty' => [...$ways($chat), 'embeddings' => ['https://router.requesty.ai/v1/embeddings']],
        'qwen' => [...$ways($chat), 'embeddings' => ['https://dashscope-intl.aliyuncs.com/api/v1/services/embeddings/'], 'image' => [$chat]],
        'xai' => [...$ways($chat), 'image' => ['https://api.x.ai/v1/images/generations']],
        default => $ways($chat),
    };
}

/** What the app asks for, with this name in its place. Returns the addresses the requests went to. */
function runPropertySentTo(string $provider, string $what, string $name): array
{
    FakeProvider::configure();
    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.replicate.use_sync_mode', false);
    config()->set('prism.providers.azure.url', $provider === 'azure v1' ? 'https://example.openai.azure.com/openai/v1' : 'https://example.openai.azure.com');
    config()->set('prism.providers.azure.api_version', $provider === 'azure v1' ? 'v1' : '2024-10-21');
    config()->set('prism.providers.azure.deployment_name', str_ends_with($what, ' by deployment') ? $name : null);

    if (str_ends_with($what, ' of a project')) {
        config()->set('prism.providers.vertex.project_id', $name);
    }

    if (str_ends_with($what, ' of a region')) {
        config()->set('prism.providers.vertex.region', $name);
    }

    $using = ['openai chat' => 'openai', 'azure v1' => 'azure'][$provider] ?? $provider;
    $way = preg_replace('/ (by|of|with) .*$/s', '', $what);
    $model = preg_match('/ (by (deployment|voice|prediction)|of a (project|region))$/', $what) === 1 ? 'm' : $name;
    $sent = [];
    $answer = function (string $address) use (&$sent, $provider, $what, $name): string {
        $sent[] = $address;

        if (count($sent) > 20) {
            throw new RuntimeException('This does not end.');
        }

        return match (true) {
            $provider === 'replicate' => FakeProvider::json(['id' => str_ends_with($what, ' by prediction') ? $name : 'p', 'status' => count($sent) === 1 ? 'starting' : 'succeeded', 'output' => ['{"a":"done"}']]),
            $what === 'batch results' && count($sent) === 1 => FakeProvider::json(['id' => 'b', 'object' => 'batch', 'status' => 'completed', 'output_file_id' => $name, 'request_counts' => ['total' => 1, 'completed' => 1, 'failed' => 0]]),
            str_ends_with($address, '/cachedContents') => '{"name":"cachedContents/c"}',
            in_array($provider, FakeProvider::ALL, true) => FakeProvider::whole($provider, FakeProvider::reply('{"a":"done"}')),
            default => '',
        };
    };

    Http::swap(new Factory);
    Http::fake(fn (Request $request) => Http::response($answer($request->url())))->preventStrayRequests();

    $go = function () use ($using, $way, $model, $name, $what): void {
        $text = fn (object $pending): object => str_ends_with($what, 'cached start')
            ? $pending->using($using, $model)->withSystemPrompt(str_repeat('a long start ', 2000))->withPrompt('go')->withProviderOptions(['cachePrefix' => true])
            : $pending->using($using, $model)->withPrompt('go');
        $batch = fn (): object => Prism::batch()->using($using);
        $files = fn (): object => Prism::files()->using($using);

        match ($way) {
            'text' => $text(Prism::text())->asText(),
            'stream' => iterator_to_array($text(Prism::text())->asStream(), false),
            'structured' => $text(Prism::structured())->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured(),
            'embeddings' => Prism::embeddings()->using($using, $model)->fromInput('a')->asEmbeddings(),
            'two embeddings' => Prism::embeddings()->using($using, $model)->fromInput('a')->fromInput('b')->asEmbeddings(),
            'image' => Prism::image()->using($using, $model)->withPrompt('go')->generate(),
            'speech' => Prism::audio()->using($using, $model)->withInput('go')->withVoice(str_ends_with($what, ' by voice') ? $name : 'v')->asAudio(),
            'batch' => $batch()->retrieve($name),
            'cancel batch' => $batch()->cancel($name),
            'batch results' => $batch()->getResults($using === 'openai' ? 'b' : $name),
            'file' => $files()->getMetadata($name),
            'delete file' => $files()->delete($name),
            'download file' => $files()->download($name),
        };
    };

    try {
        // Azure has streams that do not go through the HTTP client.
        $using === 'azure' ? FakeTransport::during(fn (string $address): string => $answer($address), $go) : $go();
    } catch (Throwable $failure) {
        // Only the addresses are of interest, and these replies fit few requests. A mistake of this test is none of them.
        if ($sent === [] && $failure instanceof Error) {
            throw $failure;
        }
    }

    return $sent;
}

/** A path as a server may read it: with each character decoded, and without its dots. */
function runPropertyPath(string $path): string
{
    for ($times = 0; $times < 4; $times++) {
        $path = rawurldecode($path);
    }

    $kept = [];

    foreach (explode('/', str_replace('\\', '/', (string) preg_replace('/[\x00-\x20\x7F]/', '', $path))) as $segment) {
        if ($segment === '..') {
            array_pop($kept);
        } elseif ($segment !== '.') {
            $kept[] = $segment;
        }
    }

    return implode('/', $kept);
}

/** What is wrong with this address for a request whose address starts and ends so, or null. */
function runPropertyElsewhere(string $address, array $own): ?string
{
    [$start, $end, $query, $single] = [$own[0], $own[1] ?? null, $own[2] ?? '', $own[3] ?? false];

    if (preg_match('~\A(https?://[^/?#\\\\]*)([^?#]*)([?][^#]*)?\z~', $address, $parts) !== 1 || preg_match('/[\x00-\x20\x7F]/', $address) === 1) {
        return 'goes to no plain address';
    }

    preg_match('~\A(https?://[^/]*)(.*)\z~', $start, $begin);

    if ($parts[1] !== $begin[1]) {
        return 'goes to another host';
    }

    foreach ([rawurldecode($parts[2]), runPropertyPath($parts[2])] as $path) {
        if (! str_starts_with($path, $begin[2])) {
            return 'goes beside the own path';
        }

        if ($end === null) {
            continue;
        }

        $rest = substr($path, strlen($begin[2]));
        $name = str_starts_with($end, '/:') ? (string) preg_replace($end, '', $rest, count: $ends) : substr($rest, 0, strlen($rest) - strlen($end));
        $ends ??= str_ends_with($rest, $end);

        if (! $ends || $name === '' || ($single && str_contains($name, '/'))) {
            return 'asks for something else';
        }

        unset($ends);
    }

    return ($parts[3] ?? '') === $query ? null : 'has another query';
}

/** What is wrong with the addresses of a request for a region of Vertex, where the region is in the host and in the path. */
function runPropertyOtherRegion(array $sent, ?string $real): ?string
{
    foreach ($sent as $address) {
        if (preg_match('~\Ahttps://(?:[a-z0-9-]*[a-z0-9]-aiplatform|aiplatform|aiplatform[.][a-z]+[.]rep)[.]googleapis[.]com/v1/projects/p/locations/([a-z0-9-]+)/publishers/google/models/m:(generateContent|predict|streamGenerateContent[?]alt=sse)\z~', $address, $parts) !== 1) {
            return "a request goes to no address of Vertex: {$address}";
        }

        if ($real !== null && $parts[1] !== $real) {
            return "a request goes to another region than {$real}: {$address}";
        }
    }

    return $real !== null && $sent === [] ? "a good region was refused: {$real}" : null;
}

/** Names as the providers give them, and made from the same characters. */
function runPropertyRealName(bool $single): string
{
    $letters = ['a', 'b', 'x', 'M', 'Q', '0', '3', '7', '-', '_', '.', ':', '@'];

    return match (mt_rand(0, 2)) {
        0 => 'n'.implode('', array_map(fn (): string => runPropertyPick($letters), range(1, mt_rand(1, 40)))),
        1 => runPropertyPick(['msgbatch_01HkcTjaV5uDC8jWR4ZsDV8d', 'batch_abc123', 'file-Xy9kLm2', 'file_011CNha8iCJcU1wXNR6q4V8w', '21m00Tcm4TlvDq8ikWAM', 'gm3qorzdhgbfurvjtvhg6dckhu', 'my-project-123', 'example.com:my-project', '123456789012', 'gemini-3-pro', 'gemini-3-pro-preview-11-2025', 'imagen-3.0-generate-002', 'text-embedding-004', 'text-embedding-005@default', 'gpt-5.1', 'Prod_Chat.v2', 'ft:gpt-5:my-org::8x', 'llama3.2:latest', 'v1..2']),
        default => $single ? 'x'.mt_rand() : runPropertyPick(['models/gemini-3-pro', 'tunedModels/my-model-ab12', 'publishers/google/models/gemini-3-pro', 'meta-llama/llama-3.3', 'owner/name:0f1e2d3c']),
    };
}

it('sends a request only to the address of its provider', function (string $provider): void {
    runProperty('address', $provider, function () use ($provider): array {
        $what = runPropertyPick(array_keys(runPropertyAddresses($provider)));
        $real = runPropertyChance(3);

        return ['what' => $what, 'real' => $real, 'name' => $real && str_ends_with($what, ' of a region') ? [runPropertyPick(['us-central1', 'europe-west4', 'asia-southeast1', 'northamerica-northeast1', 'me-central2', 'global', 'eu', 'us'])] : ($real ? [...($provider === 'perplexity' ? ['a/'] : []), runPropertyRealName(runPropertyAddresses($provider)[$what][3] ?? false)] : [...(runPropertyChance(5) ? [runPropertyPick(['https://', 'http://', '//']), 'other.example/'] : []), ...(runPropertyChance(12) ? [runPropertyPick(['/', '//', '///'])] : array_map(fn (): string => runPropertyPick([
            '..', '..', '../', '../', '../../', '/', '/', '\\', '.', '%2e%2e', '%2E.', '%2f', '%2F', '%5c', '%252e%252e%252f', '?', '?a=b', '#', '#a', '@', ':', ':443', '//', 'https://', 'HTTP://', 'https:', 'other.example', '@other.example', '.other.example/',
            "\n", "\r\n", "\t", ' ', "\0", "\x7F", "\u{A0}", "\u{200B}", "\u{202E}", "\u{2025}", "\u{FF0E}\u{FF0E}", "\u{FF0F}", "\u{2215}", '{', '}', '{x}', '{+x}', ';', '&', '=', '+', '*', '%', 'm', 'm', 'models', 'gemini-3-pro', 'file_1', 'content', 'cancel', ':generateContent',
        ]), range(1, mt_rand(1, 6))))])];
    }, function (array $case) use ($provider): ?string {
        $name = implode('', $case['name']);
        $own = runPropertyAddresses($provider)[$case['what']];

        if ($case['real'] && $name === '') {
            return null;
        }

        $sent = runPropertySentTo($provider, $case['what'], $name);

        if (str_ends_with($case['what'], ' of a region')) {
            return runPropertyOtherRegion($sent, $case['real'] ? $name : null);
        }

        $mine = array_values(array_filter($sent, fn (string $address): bool => $address !== ($own[4] ?? null)));

        foreach ($mine as $address) {
            if (($wrong = runPropertyElsewhere($address, $own)) !== null) {
                return "a request {$wrong}: ".FakeProvider::json(mb_scrub($address));
            }
        }

        if (! $case['real']) {
            return null;
        }

        if ($provider === 'azure' && $sent !== [] && $mine === []) {
            return null;
        }

        if ($mine === []) {
            return "a good name was refused: {$name}";
        }

        return isset($own[1]) && ! str_starts_with(rawurldecode($mine[0]), $own[0].$name) ? 'the name is not in the address: '.$mine[0] : null;
    });
})->with(runPropertyProviders([...FakeProvider::ALL, ...FakeProvider::OTHERS]));
