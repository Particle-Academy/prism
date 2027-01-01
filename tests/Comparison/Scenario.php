<?php

declare(strict_types=1);

namespace Tests\Comparison;

/**
 * Makes up one case: what is asked of Prism, and what the provider answers.
 * The same seed, provider, mode and number always give the same case, so both
 * checkouts get exactly the same one.
 *
 * A case is plain data. `Replies` turns its steps into the provider's format.
 */
class Scenario
{
    public const PROVIDERS = [
        'anthropic', 'deepseek', 'gemini', 'groq', 'mistral', 'ollama',
        'openai', 'openrouter', 'perplexity', 'xai', 'z',
    ];

    public const MODES = ['text', 'structured', 'stream', 'cut'];

    /** Finish reasons a provider can give besides the normal ones. `weird` is one Prism doesn't know. */
    protected const ODD_FINISHES = [
        'anthropic' => ['max_tokens', 'refusal', 'pause_turn', 'weird', 'tool_use'],
        'gemini' => ['MAX_TOKENS', 'SAFETY', 'MALFORMED_FUNCTION_CALL', 'OTHER', 'TOO_MANY_TOOL_CALLS'],
        'mistral' => ['length', 'tool_calls', 'error', 'model_length'],
        'ollama' => ['length', 'load', 'weird'],
        'openai' => ['incomplete', 'failed'],
        'chat' => ['length', 'tool_calls', 'content_filter', 'error', 'weird'],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function random(int $seed, string $provider, string $mode, int $number): array
    {
        mt_srand(crc32("{$seed}/{$provider}/{$mode}/{$number}"));

        $steps = [];
        $stepCount = mt_rand(1, 4);

        for ($i = 0; $i < $stepCount; $i++) {
            $steps[] = self::randomStep($provider, $mode, $i, $i === $stepCount - 1);
        }

        // Mostly without tools where Prism refuses them, or nothing else would be compared.
        $tools = $provider === 'perplexity' || ($provider === 'z' && $mode === 'structured') ? self::oneIn(5) : ! self::oneIn(7);

        return [
            'case' => "{$provider}/{$mode}/{$number}",
            'provider' => $provider,
            'mode' => $mode,
            'settings' => [
                'max_steps' => self::pick([0, 1, 1, 2, 3, 4]),
                'tools' => $tools,
                'tool_choice' => $tools ? self::pick([null, null, 'any', 'read']) : null,
                'resumed' => self::oneIn(3),
                'stop_reading_after' => $mode === 'stream' && self::oneIn(12) ? mt_rand(1, 12) : null,
                'throw_tool_errors' => self::oneIn(9),
            ],
            'options' => self::randomOptions($provider, $mode),
            'history' => self::randomHistory(),
            'steps' => $steps,
        ];
    }

    /**
     * A conversation whose last stream is cut: once after every event, and once
     * in the middle of every event, with complete tool steps before it or not.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function cuts(string $provider): \Generator
    {
        $call = fn (string $name): array => ['name' => $name, 'id' => "call_{$name}", 'arguments' => '{"p":"v"}'];

        $shapes = [
            'text' => ['text' => 'hello'],
            'thinking and text' => ['thinking' => true, 'text' => 'hello'],
            'a tool' => ['calls' => [$call('read')]],
            'text and two tools' => ['text' => 'hello', 'calls' => [$call('read'), $call('search')]],
            'thinking and three tools' => ['thinking' => true, 'calls' => [$call('fail'), $call('read'), $call('unknown')]],
            'a hosted tool and text' => ['hosted' => true, 'text' => 'hello'],
            'a tool, out of tokens' => ['calls' => [$call('read')], 'finish' => self::outOfTokens($provider)],
        ];

        if ($provider === 'anthropic') {
            $shapes['a paused turn'] = ['text' => 'hello', 'hosted' => true, 'finish' => 'pause_turn'];
        }

        $before = ['a tool', 'text and two tools', 'thinking and three tools', ...($provider === 'anthropic' ? ['a paused turn'] : [])];
        $number = 0;

        foreach ($shapes as $name => $shape) {
            $events = count(Replies::stream($provider, self::step($shape)));

            foreach ([0, 1, 2] as $completeSteps) {
                foreach ($completeSteps === 0 ? [null] : $before as $earlier) {
                    foreach ([1, 2, 4] as $maxSteps) {
                        if ($maxSteps <= $completeSteps) {
                            continue;
                        }

                        for ($cut = 0; $cut <= $events * 2; $cut++) {
                            yield $number => [
                                'case' => "{$provider}/cut/{$number}",
                                'provider' => $provider,
                                'mode' => 'cut',
                                'settings' => [
                                    'max_steps' => $maxSteps,
                                    'tools' => $provider !== 'perplexity',
                                    'tool_choice' => null,
                                    'resumed' => false,
                                    'stop_reading_after' => null,
                                    'throw_tool_errors' => false,
                                    'cut_stream' => $name,
                                    'cut_after_event' => intdiv($cut, 2),
                                    'cut_inside_the_next' => $cut % 2 === 1,
                                    'complete_steps_before' => $completeSteps,
                                ],
                                'options' => [],
                                'history' => [],
                                'steps' => [
                                    ...array_fill(0, $completeSteps, self::step($shapes[$earlier] ?? [])),
                                    self::step(['cut' => $cut] + $shape),
                                    self::step($shapes['text']),
                                ],
                            ];

                            $number++;
                        }
                    }
                }
            }
        }
    }

    /**
     * One answer of the provider, without anything unusual unless it's given.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function step(array $values = []): array
    {
        return $values + [
            'number' => 0,
            'text' => '',
            'thinking' => false,
            'calls' => [],
            'hosted' => false,              // a tool the provider runs itself
            'finish' => null,               // an unusual finish reason
            'status' => 200,
            'error' => false,               // an error in the body of a 200
            'error_position' => 100,        // where in the stream, in percent
            'refusal' => false,
            'usage' => 'normal',            // normal, detailed or missing
            'usage_last' => false,          // in a last chunk of its own
            'no_choices' => false,
            'null_content' => false,
            'empty_call_list' => false,
            'structured_tool' => false,     // Anthropic's tool for structured output
            'rate_limits' => null,          // normal or odd
            'piece' => 5,                   // characters per text chunk
            'calls_together' => false,      // all calls in one chunk
            'call_index' => true,
            'argument_cuts' => [3, 2],
            'no_ending' => false,           // the chunk with the finish reason is missing
            'unknown_chunk' => false,
            'empty_body' => false,
            'done_marker' => true,
            'crlf' => false,
            'keep_alive' => false,
            'cut' => null,                  // half events: 3 is after one event and a half
            'cut_at' => null,               // percent of the bytes
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function randomStep(string $provider, string $mode, int $number, bool $last): array
    {
        $calls = [];
        $callCount = $last && ! self::oneIn(4) ? 0 : mt_rand(0, 3);

        for ($i = 0; $i < $callCount; $i++) {
            $calls[] = [
                'name' => self::randomToolName($provider),
                'id' => self::oneIn(5) ? self::pick([null, '', 'same', 'same']) : "call_{$number}_{$i}",
                'arguments' => self::oneIn(12)
                    ? self::pick(['{"p":"v"', '{"other":1}', '', 'null'])
                    : self::pick(['{}', '{"p":"v"}', '{"p":"w"}']),
            ];
        }

        return self::step([
            'number' => $number,
            'text' => self::pick(['', '{"x":"1"}', 'hello']),
            'thinking' => self::oneIn(2),
            'calls' => $calls,
            'hosted' => self::oneIn(6),
            'finish' => self::oneIn(5) ? self::pick(self::ODD_FINISHES[$provider] ?? self::ODD_FINISHES['chat']) : null,
            'status' => self::oneIn(15) ? self::pick([400, 401, 413, 429, 500, 503, 529]) : 200,
            'error' => self::oneIn(15),
            'error_position' => mt_rand(0, 100),
            'refusal' => self::oneIn(14),
            'usage' => self::pick(['normal', 'normal', 'normal', 'detailed', self::oneIn(4) ? 'missing' : 'normal']),
            'usage_last' => self::oneIn(2),
            'no_choices' => self::oneIn(30),
            'null_content' => self::oneIn(4),
            'empty_call_list' => self::oneIn(5),
            'structured_tool' => $mode === 'structured' && self::oneIn(4),
            'rate_limits' => self::oneIn(6) ? self::pick(['normal', 'odd']) : null,
            'piece' => mt_rand(1, 5),
            'calls_together' => self::oneIn(2),
            'call_index' => ! self::oneIn(20),
            'argument_cuts' => [mt_rand(0, 9), mt_rand(0, 4)],
            'no_ending' => self::oneIn(13),
            'unknown_chunk' => self::oneIn(25),
            'empty_body' => self::oneIn(20),
            'done_marker' => self::oneIn(2),
            'crlf' => self::oneIn(8),
            'keep_alive' => self::oneIn(8),
            'cut_at' => self::oneIn(20) ? mt_rand(1, 99) : null,
        ]);
    }

    protected static function randomToolName(string $provider): string
    {
        // Some Llama models put the arguments in the name.
        if ($provider === 'groq' && self::oneIn(15)) {
            return self::pick(['read,{"p":"v"}', 'read,{broken', 'fail,{}']);
        }

        return self::pick(['read', 'read', 'read', 'write', 'search', 'search', 'search_fail', 'unknown', 'fail', self::oneIn(3) ? 'crash' : 'read']);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function randomOptions(string $provider, string $mode): array
    {
        return array_filter([
            'system_prompt' => self::oneIn(4),
            'max_tokens' => self::oneIn(4) ? 50 : null,
            'temperature' => self::oneIn(4) ? 0.5 : null,
            'top_p' => self::oneIn(6) ? 0.9 : null,
            'google_search' => $provider === 'gemini' && self::oneIn(4),
            'provider_options' => match (true) {
                $provider === 'ollama' && self::oneIn(4) => ['thinking' => true, 'keep_alive' => '5m', 'seed' => 1],
                $provider === 'xai' && self::oneIn(4) => ['thinking' => ['enabled' => self::oneIn(2)]],
                $provider === 'anthropic' && $mode === 'structured' && self::oneIn(2) => ['use_tool_calling' => true],
                default => null,
            },
        ]);
    }

    /**
     * Earlier turns of the conversation, for a request that resumes one.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function randomHistory(): array
    {
        $turns = [];
        $turnCount = mt_rand(1, 3);

        for ($turn = 0; $turn < $turnCount; $turn++) {
            $calls = [];
            $callCount = mt_rand(0, 2);

            for ($i = 0; $i < $callCount; $i++) {
                $calls[] = [
                    'id' => self::pick(["old_{$turn}_{$i}", 'same']),
                    'name' => self::pick(['read', 'removed_tool']),
                    'arguments' => self::pick([[], ['p' => 'v'], '{"p":"v"}']),
                    'result' => self::pick(['result', 7, ['a' => 1]]),
                ];
            }

            $turns[] = [
                'text' => self::pick(['', 'so']),
                'calls' => $calls,
                'question' => $calls === [] || self::oneIn(2),
            ];
        }

        return $turns;
    }

    protected static function outOfTokens(string $provider): string
    {
        return match ($provider) {
            'anthropic' => 'max_tokens',
            'gemini' => 'MAX_TOKENS',
            'openai' => 'incomplete',
            default => 'length',
        };
    }

    protected static function oneIn(int $number): bool
    {
        return mt_rand(1, $number) === 1;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected static function pick(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }
}
