<?php

declare(strict_types=1);

namespace Tests\Property;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * A provider that answers with replies written down here, and the record of
 * what a run did with them: the requests it sent, the tools that ran, and what
 * the app was given. The wire forms follow the documentation of each provider
 * and its recorded replies in tests/Fixtures, never the source under test.
 *
 * A reply: `text`, `calls` (each `id`, `name`, `args`, and `raw` when its
 * arguments are to stand on the wire as that text), `end` (calls, stop, length
 * or filter), `usage` (`in`, `cached`, `out`, `thoughts`), how it is cut into
 * chunks (`pieces`, `own`), and for an error `error` with `at`.
 *
 * `after` is an error behind the whole reply, and `late` puts the calls behind
 * its end. `azure v1` is the address of Azure that is streamed without the HTTP
 * client. `openai` is the Responses API; `openai chat` is Chat Completions.
 */
final class FakeProvider
{
    /** Providers whose replies hold calls, with the ways to ask that run tools. */
    public const TOOLS = [
        'anthropic' => ['text', 'stream', 'structured'],
        'azure' => ['text', 'stream'],
        'azure v1' => ['text', 'stream'],
        'deepseek' => ['text', 'stream'],
        'gemini' => ['text', 'stream', 'structured'],
        'groq' => ['text', 'stream'],
        'mistral' => ['text', 'stream', 'structured'],
        'ollama' => ['text', 'stream'],
        'openai' => ['text', 'stream', 'structured'],
        'openai chat' => ['text', 'stream'],
        'openrouter' => ['text', 'stream', 'structured'],
        'qwen' => ['text', 'stream'],
        'requesty' => ['text', 'stream', 'structured'],
        'vertex' => ['text', 'stream', 'structured'],
        'xai' => ['text', 'stream'],
        'z' => ['text', 'stream'],
    ];

    /** Every provider of these tests. */
    public const ALL = ['anthropic', 'azure', 'azure v1', 'deepseek', 'gemini', 'groq', 'mistral', 'ollama', 'openai', 'openai chat', 'openrouter', 'perplexity', 'qwen', 'replicate', 'requesty', 'vertex', 'xai', 'z'];

    /** Providers that answer no text, with a name or an id in the address of a request. */
    public const OTHERS = ['elevenlabs', 'voyageai'];

    /** Stands for a reply without the field. */
    public const LEFT_OUT = '~left out~';

    private const ENDS = [
        'anthropic' => ['calls' => 'tool_use', 'stop' => 'end_turn', 'length' => 'max_tokens', 'filter' => 'refusal'],
        'gemini' => ['calls' => 'STOP', 'stop' => 'STOP', 'length' => 'MAX_TOKENS', 'filter' => 'SAFETY'],
        'vertex' => ['calls' => 'STOP', 'stop' => 'STOP', 'length' => 'MAX_TOKENS', 'filter' => 'SAFETY'],
        'ollama' => ['calls' => 'stop', 'stop' => 'stop', 'length' => 'length', 'filter' => 'stop'],
        'chat' => ['calls' => 'tool_calls', 'stop' => 'stop', 'length' => 'length', 'filter' => 'content_filter'],
        'mistral' => ['calls' => 'tool_calls', 'stop' => 'stop', 'length' => 'length', 'filter' => 'length'],
        'z' => ['calls' => 'tool_calls', 'stop' => 'stop', 'length' => 'length', 'filter' => 'sensitive'],
    ];

    /** @param  array<string, mixed>  $more */
    public static function reply(string $text, array $more = []): array
    {
        return [...['text' => $text, 'calls' => [], 'end' => 'stop', 'usage' => ['in' => 1, 'cached' => null, 'out' => 1, 'thoughts' => null], 'pieces' => 1, 'own' => true, 'error' => self::LEFT_OUT, 'at' => null], ...$more];
    }

    /** Whether this provider reports cached input and reasoning beside the two totals. */
    public static function breaksDown(string $provider): array
    {
        return match ($provider) {
            'qwen', 'perplexity', 'replicate' => ['cached' => false, 'thoughts' => false],
            'anthropic', 'ollama' => ['cached' => true, 'thoughts' => false],
            'mistral' => ['cached' => true, 'thoughts' => false],
            'z' => ['cached' => true, 'thoughts' => false],
            default => ['cached' => true, 'thoughts' => true],
        };
    }

    public static function json(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** The arguments of a call as its provider writes them. */
    private static function arguments(array $call): string
    {
        return $call['raw'] ?? self::json((object) $call['args']);
    }

    /** What the provider says it counted, in its own words. */
    public static function usage(string $provider, array $usage): array
    {
        ['in' => $in, 'cached' => $cached, 'out' => $out, 'thoughts' => $thoughts] = $usage;
        $all = $in + ($cached ?? 0);
        $has = fn (?int $count, array $fields): array => $count === null ? [] : $fields;

        return match ($provider) {
            'anthropic' => ['input_tokens' => $in, ...$has($cached, ['cache_read_input_tokens' => $cached]), 'output_tokens' => $out],
            'gemini', 'vertex' => ['promptTokenCount' => $all, ...$has($cached, ['cachedContentTokenCount' => $cached]), 'candidatesTokenCount' => $out - ($thoughts ?? 0), ...$has($thoughts, ['thoughtsTokenCount' => $thoughts]), 'totalTokenCount' => $all + $out],
            'ollama' => ['prompt_eval_count' => $all, ...$has($cached, ['prompt_eval_cached_count' => $cached]), 'eval_count' => $out],
            'openai' => ['input_tokens' => $all, ...$has($cached, ['input_tokens_details' => ['cached_tokens' => $cached]]), 'output_tokens' => $out, ...$has($thoughts, ['output_tokens_details' => ['reasoning_tokens' => $thoughts]]), 'total_tokens' => $all + $out],
            'qwen', 'perplexity' => ['input_tokens' => $in, 'output_tokens' => $out, 'total_tokens' => $in + $out],
            default => [
                'prompt_tokens' => $all,
                // xAI counts reasoning beside the completion, every other one inside it.
                'completion_tokens' => $provider === 'xai' ? $out - ($thoughts ?? 0) : $out,
                'total_tokens' => $all + $out,
                ...$has($cached, ['prompt_tokens_details' => ['cached_tokens' => $cached], ...($provider === 'deepseek' ? ['prompt_cache_hit_tokens' => $cached, 'prompt_cache_miss_tokens' => $in] : [])]),
                ...$has($thoughts, ['completion_tokens_details' => ['reasoning_tokens' => $thoughts]]),
            ],
        };
    }

    private static function end(string $provider, string $end): string
    {
        return (self::ENDS[$provider] ?? self::ENDS['chat'])[$end];
    }

    private static function withId(array $call, string $field = 'id'): array
    {
        return ($call['id'] ?? null) === null ? [] : [$field => $call['id']];
    }

    /** A whole reply as it stands on the wire. */
    public static function whole(string $provider, array $reply): string
    {
        $error = $reply['error'] === self::LEFT_OUT ? [] : self::errorFields($provider, $reply['error']);

        if ($reply['at'] === 'alone') {
            return self::json($error);
        }

        $calls = $reply['calls'];
        $end = self::end($provider, $reply['end']);
        $usage = self::usage($provider, $reply['usage']);

        $body = match ($provider) {
            'anthropic' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'stop_reason' => $end, 'usage' => $usage, 'content' => [
                ...($reply['text'] === '' ? [] : [['type' => 'text', 'text' => $reply['text']]]),
                ...array_map(fn (array $call): array => ['type' => 'tool_use', 'id' => $call['id'], 'name' => $call['name'], 'input' => (object) $call['args']], $calls),
            ]],
            'gemini', 'vertex' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [
                ...($reply['text'] === '' ? [] : [['text' => $reply['text']]]),
                ...array_map(fn (array $call): array => ['functionCall' => [...self::withId($call), 'name' => $call['name'], 'args' => (object) $call['args']]], $calls),
            ]], 'finishReason' => $end]], 'usageMetadata' => $usage, 'modelVersion' => 'm'],
            'ollama' => ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $reply['text'], ...($calls === [] ? [] : ['tool_calls' => array_map(fn (array $call): array => ['function' => ['name' => $call['name'], 'arguments' => (object) $call['args']]], $calls)])], 'done' => true, 'done_reason' => $end, ...$usage],
            'openai' => ['error' => null, ...self::openai($reply)],
            'perplexity' => ['id' => 'r', 'object' => 'response', 'model' => 'm', 'status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $reply['text']]]]], 'usage' => $usage],
            'replicate' => ['id' => 'p', 'model' => 'm', 'version' => 'v', 'status' => 'succeeded', 'input' => (object) [], 'output' => mb_str_split($reply['text'], 3) ?: [''], 'logs' => '', 'metrics' => ['input_token_count' => $reply['usage']['in'], 'output_token_count' => $reply['usage']['out']]],
            default => self::chat($provider, $reply, $usage, $end),
        };

        return self::json([...$body, ...$error]);
    }

    private static function chat(string $provider, array $reply, array $usage, string $end): array
    {
        $message = ['role' => 'assistant', 'content' => $reply['text'], ...($reply['calls'] === [] ? [] : [
            'tool_calls' => array_map(fn (array $call, int $at): array => ['index' => $at, 'id' => $call['id'], 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => self::arguments($call)]], $reply['calls'], array_keys($reply['calls'])),
        ])];

        return $provider === 'qwen'
            ? ['request_id' => 'r', 'output' => ['choices' => [['message' => $message, 'finish_reason' => $end]]], 'usage' => $usage]
            : ['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $end]], 'usage' => $usage];
    }

    private static function openai(array $reply): array
    {
        $done = in_array($reply['end'], ['calls', 'stop'], true);

        return [
            'id' => 'resp_1', 'object' => 'response', 'model' => 'm',
            'status' => $done ? 'completed' : 'incomplete',
            ...($done ? [] : ['incomplete_details' => ['reason' => $reply['end'] === 'length' ? 'max_output_tokens' : 'content_filter']]),
            'output' => [
                ...($reply['text'] === '' ? [] : [['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => $done ? 'completed' : 'incomplete', 'content' => [['type' => 'output_text', 'text' => $reply['text'], 'annotations' => []]]]]),
                ...array_map(fn (array $call, int $at): array => ['id' => "fc_{$at}_".$call['id'], 'type' => 'function_call', 'status' => 'completed', 'call_id' => $call['id'], 'name' => $call['name'], 'arguments' => self::arguments($call)], $reply['calls'], array_keys($reply['calls'])),
            ],
            'usage' => self::usage('openai', $reply['usage']),
        ];
    }

    /** @return list<string> */
    private static function cut(string $text, int $pieces): array
    {
        $letters = mb_str_split($text);

        return $letters === [] ? [''] : array_map(implode(...), array_chunk($letters, max(1, (int) ceil(count($letters) / $pieces))));
    }

    /**
     * A streamed reply, frame by frame.
     *
     * @return list<string>
     */
    public static function frames(string $provider, array $reply): array
    {
        $sse = fn (array $data): string => (isset($data['type']) && $provider !== 'perplexity' ? "event: {$data['type']}\n" : '').'data: '.self::json($data)."\n\n";
        $usage = self::usage($provider, $reply['usage']);
        $end = self::end($provider, $reply['end']);
        $text = $reply['text'] === '' ? [] : self::cut($reply['text'], $reply['pieces']);
        $calls = $reply['calls'];
        $frames = [];

        if ($reply['at'] === 'alone') {
            return [$provider === 'ollama' ? self::json(['error' => $reply['error']])."\n" : self::errorFrame($provider, $reply['error'])];
        }

        if ($provider === 'anthropic') {
            $frames[] = $sse(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'stop_reason' => null, 'usage' => [...$usage, 'output_tokens' => 1]]]);
            $index = 0;

            if ($text !== []) {
                $frames[] = $sse(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]);

                foreach ($text as $piece) {
                    $frames[] = $sse(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $piece]]);
                }

                $frames[] = $sse(['type' => 'content_block_stop', 'index' => 0]);
                $index = 1;
            }

            foreach ($calls as $call) {
                $frames[] = $sse(['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $call['id'], 'name' => $call['name'], 'input' => (object) []]]);

                foreach (self::cut(self::arguments($call), $reply['pieces']) as $piece) {
                    $frames[] = $sse(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]]);
                }

                $frames[] = $sse(['type' => 'content_block_stop', 'index' => $index++]);
            }

            $frames[] = $sse(['type' => 'message_delta', 'delta' => ['stop_reason' => $end, 'stop_sequence' => null], 'usage' => ['output_tokens' => $reply['usage']['out']]]);
            $frames[] = $sse(['type' => 'message_stop']);
        } elseif (in_array($provider, ['gemini', 'vertex'], true)) {
            $parts = [
                ...array_map(fn (string $piece): array => ['text' => $piece], $text),
                ...array_map(fn (array $call): array => ['functionCall' => [...self::withId($call), 'name' => $call['name'], 'args' => (object) $call['args']]], $calls),
            ];
            $parts = $reply['own'] || $parts === [] ? [...$parts, ['text' => '']] : $parts;

            foreach ($parts as $at => $part) {
                $last = $at === count($parts) - 1;
                // The counts of each chunk are the running total.
                $frames[] = $sse(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], ...($last ? ['finishReason' => $end] : [])]], 'usageMetadata' => $last ? $usage : [...$usage, 'candidatesTokenCount' => min(1, $usage['candidatesTokenCount'])], 'modelVersion' => 'm']);
            }
        } elseif ($provider === 'ollama') {
            $line = fn (array $message, array $more): string => self::json(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', ...$message], ...$more])."\n";

            foreach ($text as $piece) {
                $frames[] = $line(['content' => $piece], ['done' => false]);
            }

            foreach ($calls as $call) {
                $frames[] = $line(['tool_calls' => [['function' => ['name' => $call['name'], 'arguments' => (object) $call['args']]]]], ['done' => false]);
            }

            $frames[] = $line([], ['done' => true, 'done_reason' => $end, ...$usage]);
        } elseif ($provider === 'openai') {
            $whole = self::openai($reply);
            $frames[] = $sse(['type' => 'response.created', 'response' => [...$whole, 'status' => 'in_progress', 'output' => [], 'usage' => null]]);

            foreach ($whole['output'] as $at => $item) {
                if ($item['type'] === 'message') {
                    $frames[] = $sse(['type' => 'response.output_item.added', 'output_index' => $at, 'item' => [...$item, 'status' => 'in_progress', 'content' => []]]);

                    foreach ($text as $piece) {
                        $frames[] = $sse(['type' => 'response.output_text.delta', 'output_index' => $at, 'content_index' => 0, 'item_id' => $item['id'], 'delta' => $piece]);
                    }

                    $frames[] = $sse(['type' => 'response.output_text.done', 'output_index' => $at, 'content_index' => 0, 'item_id' => $item['id'], 'text' => $reply['text']]);
                } else {
                    $frames[] = $sse(['type' => 'response.output_item.added', 'output_index' => $at, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']]);

                    foreach (self::cut($item['arguments'], $reply['pieces']) as $piece) {
                        $frames[] = $sse(['type' => 'response.function_call_arguments.delta', 'output_index' => $at, 'item_id' => $item['id'], 'delta' => $piece]);
                    }

                    $frames[] = $sse(['type' => 'response.function_call_arguments.done', 'output_index' => $at, 'item_id' => $item['id'], 'arguments' => $item['arguments']]);
                }

                $frames[] = $sse(['type' => 'response.output_item.done', 'output_index' => $at, 'item' => $item]);
            }

            $frames[] = $sse(['type' => $whole['status'] === 'completed' ? 'response.completed' : 'response.incomplete', 'response' => $whole]);
        } elseif ($provider === 'perplexity') {
            foreach ($text as $piece) {
                $frames[] = $sse(['type' => 'response.output_text.delta', 'delta' => $piece]);
            }

            $frames[] = $sse(['type' => 'response.completed', 'response' => json_decode(self::whole('perplexity', [...$reply, 'error' => self::LEFT_OUT]), true)]);
        } else {
            $frames = self::chatFrames($provider, $reply, $text, $usage, $end, $sse);
        }

        if (isset($reply['after'])) {
            $done = end($frames) === "data: [DONE]\n\n" ? [array_pop($frames)] : [];

            return [...$frames, $provider === 'ollama' ? self::json(['error' => $reply['after']])."\n" : self::errorFrame($provider, $reply['after']), ...$done];
        }

        if ($reply['error'] !== self::LEFT_OUT && $reply['at'] !== null) {
            $frame = $provider === 'ollama' ? self::json(['error' => $reply['error']])."\n" : self::errorFrame($provider, $reply['error']);
            // The error takes the place of the end of the reply.
            $frames = [...array_slice($frames, 0, (int) floor($reply['at'] * (count($frames) - 1))), $frame];
        } elseif ($reply['error'] !== self::LEFT_OUT && $provider !== 'anthropic') {
            $frames = array_map(fn (string $frame): string => self::withField($provider, $frame, $reply['error']), $frames);
        }

        return $frames;
    }

    /** The same frame with this error field where its provider has one. */
    public static function withField(string $provider, string $frame, mixed $error): string
    {
        if (preg_match('/[{].*[}]/s', $frame, $found) !== 1) {
            return $frame;
        }

        $data = json_decode($found[0]);

        if (in_array($provider, ['openai', 'perplexity'], true)) {
            if (! isset($data->response)) {
                return $frame;
            }

            $data->response->error = $error;
        } else {
            foreach (self::errorFields($provider, $error) as $field => $value) {
                $data->{$field} = $value;
            }
        }

        return str_replace($found[0], self::json($data), $frame);
    }

    /** @param  list<string>  $text */
    private static function chatFrames(string $provider, array $reply, array $text, array $usage, string $end, callable $sse): array
    {
        $deltas = [['role' => 'assistant', 'content' => ''], ...array_map(fn (string $piece): array => ['content' => $piece], $text)];

        $calls = $reply['calls'];

        foreach (($reply['late'] ?? false) ? [] : $calls as $at => $call) {
            // The first piece names the call, the others only hold more of its arguments.
            foreach (self::cut(self::arguments($call), $reply['pieces']) as $number => $piece) {
                $deltas[] = ['tool_calls' => [$number === 0
                    ? ['index' => $at, 'id' => $call['id'], 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => $piece]]
                    : ['index' => $at, 'function' => ['arguments' => $piece]]]];
            }
        }

        // Azure and OpenAI send the counts in a chunk of their own without a choice, OpenRouter in one that repeats the end.
        $after = in_array($provider, ['azure', 'azure v1', 'openai chat', 'openrouter'], true) || ($provider === 'xai' && $reply['own']);
        $deltas = $reply['own'] || count($deltas) === 1 || $reply['calls'] === [] ? [...$deltas, []] : $deltas;
        $frames = [];

        foreach ($deltas as $at => $delta) {
            $last = $at === count($deltas) - 1;
            $frames[] = $sse($provider === 'qwen'
                // The counts of each chunk are the running total.
                ? ['request_id' => 'r', 'output' => ['choices' => [['message' => ['role' => 'assistant', 'content' => '', ...$delta], 'finish_reason' => $last ? $end : 'null']]], 'usage' => $last ? $usage : [...$usage, 'output_tokens' => min(1, $usage['output_tokens'])]]
                : ['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $last ? $end : null]], ...($last && ! $after ? ['usage' => $usage] : [])]);
        }

        if (($reply['late'] ?? false) && $calls !== []) {
            // The end comes first, and then each call whole.
            foreach ($calls as $at => $call) {
                $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => $at, 'id' => $call['id'], 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => self::arguments($call)]]]];
                $frames[] = $sse($provider === 'qwen'
                    ? ['request_id' => 'r', 'output' => ['choices' => [['message' => $message, 'finish_reason' => 'null']]], 'usage' => $usage]
                    : ['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'delta' => $message, 'finish_reason' => null]]]);
            }
        }

        if ($after) {
            $frames[] = $sse(['id' => 'c', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'm', 'choices' => $provider === 'openrouter' ? [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => $end]] : [], 'usage' => $usage]);
        }

        return $provider === 'qwen' ? $frames : [...$frames, "data: [DONE]\n\n"];
    }

    /** The fields of a body that name an error. Qwen has two at the top, also in a good answer. */
    private static function errorFields(string $provider, mixed $error): array
    {
        return match (true) {
            $provider !== 'qwen' => ['error' => $error],
            $error === [] => ['code' => '', 'message' => ''],
            // Every value of it is empty.
            is_array($error) && array_filter($error) === [] => ['code' => $error['code'] ?? null, 'message' => $error['message'] ?? null],
            is_array($error) => ['code' => (string) ($error['code'] ?? $error['type'] ?? 'InternalError'), 'message' => $error['message'] ?? ''],
            default => ['code' => (string) $error === '' ? $error : 'InternalError', 'message' => $error],
        };
    }

    /** An error in the middle of a stream, in the words of its provider. */
    public static function errorFrame(string $provider, mixed $error): string
    {
        $data = match ($provider) {
            'anthropic' => ['type' => 'error', 'error' => $error],
            'openai' => [...(is_array($error) ? $error : ['message' => $error]), 'type' => 'error', 'sequence_number' => 1],
            'perplexity' => ['type' => 'response.failed', 'response' => ['id' => 'r', 'model' => 'm', 'status' => 'failed', 'output' => [], 'error' => $error]],
            default => self::errorFields($provider, $error),
        };

        return (isset($data['type']) && $provider !== 'perplexity' ? "event: {$data['type']}\n" : '').'data: '.self::json($data)."\n\n";
    }

    /** Whether this frame says why the reply ended. */
    public static function endsReply(string $provider, string $frame): bool
    {
        return preg_match(match ($provider) {
            'anthropic' => '/"stop_reason":"/',
            'gemini', 'vertex' => '/"finishReason":"/',
            'ollama' => '/"done":true/',
            'openai' => '/"type":"response\.completed"/',
            default => '/"finish_reason":"(?!null")/',
        }, $frame) === 1;
    }

    /**
     * A whole reply in which an error without a reason is all there is: the
     * fields around it are there, and nothing that was asked for.
     */
    public static function hollow(string $provider, mixed $error, bool $empty): string
    {
        $body = json_decode(self::whole($provider, self::reply('')), true);
        $field = match ($provider) {
            'anthropic' => 'content',
            'gemini', 'vertex' => 'candidates',
            'ollama' => 'message',
            'openai', 'perplexity', 'qwen', 'replicate' => 'output',
            default => 'choices',
        };
        unset($body[$field]);

        return self::json([...$body, ...($empty && $field !== 'message' ? [$field => []] : []), ...self::errorFields($provider, $error)]);
    }

    /**
     * A body that breaks off behind these bytes: it ends (`cut`), a read of it
     * fails (`fail`), it stays open and sends nothing any more (`silent`), or
     * the app stops the run while it is read (`stop`, with what throws then).
     */
    public static function breakingOff(string $body, string $how, ?\Closure $stop = null): StreamInterface
    {
        return new class(Utils::streamFor($body), $how, $stop) implements StreamInterface
        {
            use StreamDecoratorTrait;

            private StreamInterface $stream;

            private string $how = 'cut';

            private int $silent = 0;

            private ?\Closure $stop = null;

            public function __construct(StreamInterface $stream, string $how, ?\Closure $stop)
            {
                $this->stop = $stop;
                $this->stream = $stream;
                $this->how = $how;
            }

            public function read(int $length): string
            {
                // The position, as the end of a stream is known only after a read.
                if ($this->how === 'cut' || $this->stream->tell() < $this->stream->getSize()) {
                    return $this->stream->read($length);
                }

                if ($this->stop instanceof \Closure) {
                    ($this->stop)();
                }

                if ($this->how === 'fail') {
                    throw new RuntimeException('Unable to read from stream');
                }

                if (++$this->silent > 500) {
                    throw new \LogicException('Nobody stops to read from a silent stream.');
                }

                return '';
            }

            public function eof(): bool
            {
                return $this->how === 'cut' && $this->stream->eof();
            }

            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? ['timed_out' => $this->silent > 0] : ($key === 'timed_out' ? $this->silent > 0 : null);
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function getSize(): ?int
            {
                return null;
            }
        };
    }

    /** A body that hands out its bytes in parts of these sizes, and then one by one. */
    public static function inParts(string $body, array $sizes): StreamInterface
    {
        return new class(Utils::streamFor($body), $sizes) implements StreamInterface
        {
            use StreamDecoratorTrait;

            /** @var list<int> */
            private array $sizes = [];

            private StreamInterface $stream;

            /** @param  list<int>  $sizes */
            public function __construct(StreamInterface $stream, array $sizes)
            {
                $this->stream = $stream;
                $this->sizes = $sizes;
            }

            public function read(int $length): string
            {
                if ($this->sizes === []) {
                    return $this->stream->read($length);
                }

                $size = min($length, $this->sizes[0]);
                $this->sizes[0] -= $size;

                if ($this->sizes[0] === 0) {
                    array_shift($this->sizes);
                }

                return $this->stream->read($size);
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function getSize(): ?int
            {
                return null;
            }
        };
    }

    public static function configure(): void
    {
        foreach ([...self::ALL, ...self::OTHERS] as $provider) {
            config()->set("prism.providers.{$provider}.api_key", 'k');
        }

        config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/deployments/m');
        config()->set('prism.providers.azure.deployment_name', 'm');
        config()->set('prism.providers.azure.api_version', '2024-10-21');
        config()->set('prism.providers.replicate.polling_interval', 0);
        config()->set('prism.providers.vertex.project_id', 'p');
        config()->set('prism.providers.vertex.region', 'us-central1');
        config()->set('prism.providers.vertex.access_token', 't');
        config()->set('prism.providers.z.url', 'https://z.example.test');
    }

    /**
     * The tools of every run. `look` and `find` run by themselves, `pay` asks
     * first, `send` asks when `n` is over 100, and `show` belongs to the client.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $ran
     * @return list<Tool>
     */
    private static function tools(array &$ran): array
    {
        $tool = fn (string $name): Tool => (new Tool)->as($name)->for('t')->withStringParameter('q', 'q')->withNumberParameter('n', 'n', required: false)->withBooleanParameter('b', 'b', required: false);
        $note = function (string $name) use (&$ran): \Closure {
            return function (string $q, int|float|null $n = null, ?bool $b = null) use (&$ran, $name): string {
                $ran[] = [$name, ['q' => $q, ...($n === null ? [] : ['n' => $n]), ...($b === null ? [] : ['b' => $b])]];

                return self::result($q);
            };
        };

        return [
            $tool('look')->using($note('look')),
            $tool('find')->using($note('find')),
            $tool('pay')->using($note('pay'))->requiresApproval(),
            $tool('send')->using($note('send'))->requiresApproval(fn (array $args): bool => ($args['n'] ?? 0) > 100),
            $tool('show')->clientExecuted(),
        ];
    }

    /** What a tool answers for this argument, in letters every format writes the same way. */
    public static function result(string $q): string
    {
        return 'RESULT'.crc32($q).'END';
    }

    /** Whether the app has to act on this call before anything runs. */
    public static function waits(array $call): bool
    {
        return $call['name'] === 'pay' || $call['name'] === 'show' || ($call['name'] === 'send' && ($call['args']['n'] ?? 0) > 100);
    }

    /**
     * One run. The server is given the number of the request and its body, and
     * hands back a reply, or the bytes of one.
     *
     * @param  callable(int, array<string, mixed>): (array<string, mixed>|StreamInterface|string)  $server
     * @param  list<object>|null  $messages
     * @return array<string, mixed>
     */
    public static function run(string $provider, string $way, callable $server, int $maxSteps = 5, ?array $messages = null, string|ToolChoice|null $choice = null, bool $withTools = true): array
    {
        self::configure();
        config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');

        if ($provider === 'azure v1') {
            config()->set('prism.providers.azure.url', 'https://example.openai.azure.com/openai/v1');
            config()->set('prism.providers.azure.api_version', 'v1');
        }

        $name = ['openai chat' => 'openai', 'azure v1' => 'azure'][$provider] ?? $provider;
        $run = ['bodies' => [], 'ran' => [], 'text' => '', 'steps' => [], 'finish' => null, 'usage' => null, 'structured' => null, 'errors' => [], 'failure' => [], 'thrown' => null, 'lists' => true, 'messages' => $messages ?? [new UserMessage('go')]];

        Http::swap(new Factory);
        $answer = function (string $body) use (&$run, $server, $provider, $way): string|StreamInterface {
            $run['bodies'][] = $body;

            if (count($run['bodies']) > 40) {
                throw new RuntimeException('This run does not end.');
            }

            $reply = $server(count($run['bodies']) - 1, json_decode($body, true) ?? []);

            if (is_array($reply)) {
                $reply = $way === 'stream' && $provider !== 'replicate' ? implode('', self::frames($provider, $reply)) : self::whole($provider, $reply);
            }

            return $reply;
        };
        Http::fake(fn (Request $request) => Http::response($answer($request->body()), 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']))->preventStrayRequests();

        $pending = $way === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))
            : Prism::text();
        // Perplexity takes the name of a provider and a model.
        $pending = $pending->using($name, $provider === 'perplexity' ? 'a/b' : 'm')->withMessages($run['messages'])->withMaxSteps($maxSteps);

        if ($withTools && isset(self::TOOLS[$provider])) {
            $pending = $pending->withTools(self::tools($run['ran']));
        }

        if ($choice !== null) {
            $pending = $pending->withToolChoice($choice);
        }

        try {
            if ($provider === 'azure v1' && $way === 'stream') {
                FakeTransport::during(fn (string $url, string $body): string|StreamInterface => $answer($body), function () use ($pending, &$run): void {
                    self::readStream($pending->asStream(), $run);
                });

                return $run;
            }

            $way === 'stream' ? self::readStream($pending->asStream(), $run) : self::readResponse($way === 'structured' ? $pending->asStructured() : $pending->asText(), $way, $run);
        } catch (Throwable $failure) {
            $run['thrown'] = $failure::class.': '.$failure->getMessage();

            if ($failure instanceof PrismException && $failure->streamFailureUsage() !== null) {
                $run['failure'][] = $failure->streamFailureUsage();
            }
        }

        return $run;
    }

    private static function readResponse(object $response, string $way, array &$run): void
    {
        foreach ($response->steps as $step) {
            $run['steps'][] = ['text' => $step->text, 'calls' => array_map(self::call(...), array_values($step->toolCalls)), 'finish' => $step->finishReason->name, 'usage' => self::counts($step->usage)];
        }

        $run['lists'] = array_is_list($response->toolCalls ?? []) && array_filter([...$response->steps], fn (object $step): bool => ! array_is_list($step->toolCalls)) === [];
        $run['text'] = $response->text;
        $run['finish'] = $response->finishReason->name;
        $run['usage'] = self::counts($response->usage);
        $run['structured'] = $way === 'structured' ? $response->structured : null;
        // Perplexity keeps no steps of a whole reply.
        $run['messages'] = $way === 'structured' ? ($response->steps->last()->messages ?? []) : $response->messages->all();
    }

    private static function readStream(iterable $stream, array &$run): void
    {
        $events = [];
        // The streams of Azure and Replicate tell of no steps, so all they hold is one here.
        $step = 0;
        $run['steps'] = [['text' => '', 'calls' => [], 'finish' => null, 'usage' => null]];
        $started = 0;

        foreach ($stream as $event) {
            $events[] = $event;

            if ($event instanceof StepStartEvent) {
                $step = $started++;
                $run['steps'][$step] = ['text' => '', 'calls' => [], 'finish' => null, 'usage' => null];
                $run['text'] = '';
            } elseif ($event instanceof TextDeltaEvent) {
                $run['steps'][$step]['text'] .= $event->delta;
                $run['text'] .= $event->delta;
            } elseif ($event instanceof ToolCallEvent) {
                $run['steps'][$step]['calls'][] = self::call($event->toolCall);
            } elseif ($event instanceof StepFinishEvent) {
                $run['steps'][$step]['finish'] = $event->finishReason?->name;
                $run['steps'][$step]['usage'] = self::counts($event->usage);
            } elseif ($event instanceof StreamEndEvent) {
                $run['finish'] = $event->finishReason->name;
                $run['usage'] = self::counts($event->usage);
            } elseif ($event instanceof ErrorEvent) {
                $run['errors'][] = $event->message;

                if ($event->failureUsage !== null) {
                    $run['failure'][] = $event->failureUsage;
                }
            }
        }

        $run['messages'] = [...$run['messages'], ...StreamedMessages::fromEvents($events)->all()];
    }

    /** @return array{id: string, name: string, args: mixed} */
    private static function call(ToolCall $call): array
    {
        return ['id' => $call->id, 'name' => $call->name, 'args' => $call->hasMalformedArguments() ? '~malformed~' : $call->arguments()];
    }

    /** @return array{in: int, cached: ?int, out: int, thoughts: ?int}|null */
    public static function counts(?Usage $usage): ?array
    {
        return $usage === null ? null : ['in' => $usage->promptTokens, 'cached' => $usage->cacheReadInputTokens, 'out' => $usage->completionTokens, 'thoughts' => $usage->thoughtTokens];
    }

    /**
     * The questions the newest step with calls asks.
     *
     * @param  list<object>  $messages
     * @return list<array{0: ToolApprovalRequest, 1: ToolCall}>
     */
    public static function questions(array $messages): array
    {
        foreach (array_reverse($messages) as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $calls = [];

                foreach ($message->toolCalls as $call) {
                    $calls[$call->id] = $call;
                }

                return array_map(fn (ToolApprovalRequest $request): array => [$request, $calls[$request->toolCallId]], $message->toolApprovalRequests);
            }
        }

        return [];
    }
}
