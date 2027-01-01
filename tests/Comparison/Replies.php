<?php

declare(strict_types=1);

namespace Tests\Comparison;

/**
 * Turns a step of a scenario into what the provider would send.
 *
 * @phpstan-type Step array<string, mixed>
 */
class Replies
{
    protected const USAGE_DETAILS = [
        'prompt_tokens_details' => ['cached_tokens' => 1],
        'completion_tokens_details' => ['reasoning_tokens' => 1],
        'prompt_cache_hit_tokens' => 1,
    ];

    /**
     * @param  Step  $step
     * @return array{body: string, status: int, headers: array<string, string>}
     */
    public static function make(string $provider, string $mode, array $step): array
    {
        $body = in_array($mode, ['stream', 'cut'], true)
            ? self::streamBody($provider, $step)
            : self::json(self::response($provider, $step));

        return ['body' => $body, 'status' => $step['status'], 'headers' => self::headers($provider, $step)];
    }

    /**
     * The events of a stream, each as the text that goes over the wire.
     *
     * @param  Step  $step
     * @return array<int, string>
     */
    public static function stream(string $provider, array $step): array
    {
        if ($step['empty_body']) {
            return [];
        }

        $events = match ($provider) {
            'anthropic' => self::anthropicEvents($step),
            'gemini' => self::geminiEvents($step),
            'ollama' => self::ollamaEvents($step),
            'openai' => self::openaiEvents($step),
            default => self::chatEvents($provider, $step),
        };

        if ($step['error']) {
            $position = intdiv(count($events) * $step['error_position'], 100);

            array_splice($events, $position, 0, [self::error($provider)]);
        }

        return array_map(fn (array $event): string => match (true) {
            $provider === 'ollama' => self::json($event)."\n",
            isset($event['type']) => "event: {$event['type']}\ndata: ".self::json($event)."\n\n",
            default => 'data: '.self::json($event)."\n\n",
        }, $events);
    }

    /**
     * @param  Step  $step
     */
    protected static function streamBody(string $provider, array $step): string
    {
        $events = self::stream($provider, $step);

        if ($step['cut'] !== null) {
            $complete = intdiv($step['cut'], 2);
            $next = $events[$complete] ?? '';

            return implode('', array_slice($events, 0, $complete))
                .($step['cut'] % 2 === 1 ? substr($next, 0, intdiv(strlen($next), 2)) : '');
        }

        $body = implode('', $events);

        if ($body === '') {
            return '';
        }

        if ($provider !== 'ollama') {
            $body = ($step['keep_alive'] ? ": keep-alive\n\n" : '').$body;
            $body .= $step['done_marker'] && ! in_array($provider, ['anthropic', 'gemini', 'openai'], true) ? "data: [DONE]\n\n" : '';
            $body = $step['crlf'] ? str_replace("\n", "\r\n", $body) : $body;
        }

        return $step['cut_at'] === null ? $body : substr($body, 0, max(1, intdiv(strlen($body) * $step['cut_at'], 100)));
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function response(string $provider, array $step): array
    {
        if ($step['error']) {
            return self::error($provider);
        }

        return match ($provider) {
            'anthropic' => self::anthropicResponse($step),
            'gemini' => self::geminiResponse($step),
            'ollama' => self::ollamaResponse($step),
            'openai' => self::openaiResponse($step),
            default => self::chatResponse($provider, $step),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected static function error(string $provider): array
    {
        return match ($provider) {
            'anthropic' => ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'busy']],
            'gemini' => ['error' => ['code' => 503, 'message' => 'busy', 'status' => 'UNAVAILABLE']],
            'ollama' => ['error' => 'busy'],
            'openrouter' => ['error' => ['message' => 'busy', 'code' => 502, 'metadata' => ['provider_name' => 'upstream', 'raw' => 'why']]],
            default => ['error' => ['message' => 'busy', 'type' => 'server_error', 'code' => 'busy']],
        };
    }

    // Anthropic

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function anthropicBlocks(array $step): array
    {
        $blocks = [];

        if ($step['thinking']) {
            $blocks[] = ['type' => 'thinking', 'thinking' => 'why', 'signature' => 'signed'];
        }

        if ($step['text'] !== '') {
            $blocks[] = ['type' => 'text', 'text' => $step['text']];
        }

        if ($step['hosted']) {
            $blocks[] = ['type' => 'server_tool_use', 'id' => "hosted_{$step['number']}", 'name' => 'web_search', 'input' => (object) ['query' => 'q']];
        }

        foreach ($step['calls'] as $call) {
            $blocks[] = ['type' => 'tool_use', 'id' => (string) $call['id'], 'name' => $call['name'], 'input' => (object) self::arguments($call)];
        }

        if ($step['structured_tool']) {
            $blocks[] = ['type' => 'tool_use', 'id' => "answer_{$step['number']}", 'name' => 'output_structured_data', 'input' => ['x' => '2']];
        }

        return $blocks;
    }

    /**
     * @param  Step  $step
     */
    protected static function anthropicStopReason(array $step): string
    {
        return $step['finish'] ?? ($step['calls'] === [] ? 'end_turn' : 'tool_use');
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function anthropicResponse(array $step): array
    {
        return [
            'id' => "msg_{$step['number']}",
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'model',
            'content' => self::anthropicBlocks($step),
            'stop_reason' => self::anthropicStopReason($step),
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2] + ($step['usage'] === 'detailed' ? ['cache_read_input_tokens' => 1, 'cache_creation_input_tokens' => 1] : []),
        ];
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function anthropicEvents(array $step): array
    {
        $events = [['type' => 'message_start', 'message' => ['id' => "msg_{$step['number']}", 'model' => 'model', 'usage' => ['input_tokens' => 4, 'output_tokens' => 0]]]];

        foreach (self::anthropicBlocks($step) as $index => $block) {
            [$start, $deltas] = match ($block['type']) {
                'thinking' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => ''],
                    [['type' => 'thinking_delta', 'thinking' => 'why'], ['type' => 'signature_delta', 'signature' => 'signed']],
                ],
                'text' => [
                    ['type' => 'text', 'text' => ''],
                    array_map(fn (string $piece): array => ['type' => 'text_delta', 'text' => $piece], str_split((string) $block['text'], $step['piece'])),
                ],
                default => [
                    ['input' => (object) []] + $block,
                    array_map(fn (string $piece): array => ['type' => 'input_json_delta', 'partial_json' => $piece], self::pieces(self::json($block['input']), $step)),
                ],
            };

            $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start];

            foreach ($deltas as $delta) {
                $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta];
            }

            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }

        if (! $step['no_ending']) {
            $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => self::anthropicStopReason($step)], 'usage' => ['output_tokens' => 2]];
        }

        $events[] = ['type' => 'message_stop'];

        return $events;
    }

    // OpenAI's Responses API

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function openaiOutput(array $step): array
    {
        $output = [];

        if ($step['thinking']) {
            $output[] = ['type' => 'reasoning', 'id' => "rs_{$step['number']}", 'summary' => [['type' => 'summary_text', 'text' => 'why']], 'encrypted_content' => 'sealed'];
        }

        if ($step['text'] !== '') {
            $output[] = self::openaiMessage(['type' => 'output_text', 'annotations' => [], 'text' => $step['text']]);
        }

        if ($step['hosted']) {
            $output[] = ['type' => 'web_search_call', 'id' => "ws_{$step['number']}", 'status' => 'completed'];
        }

        foreach ($step['calls'] as $call) {
            $output[] = ['type' => 'function_call', 'status' => 'completed', 'id' => "fc_{$call['id']}", 'call_id' => (string) $call['id'], 'name' => $call['name'], 'arguments' => $call['arguments']];
        }

        if ($step['refusal']) {
            $output[] = self::openaiMessage(['type' => 'refusal', 'refusal' => 'no']);
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected static function openaiMessage(array $content): array
    {
        return ['type' => 'message', 'id' => 'msg', 'status' => 'completed', 'role' => 'assistant', 'content' => [$content]];
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function openaiResponse(array $step): array
    {
        return [
            'id' => "resp_{$step['number']}",
            'model' => 'model',
            'status' => $step['finish'] ?? 'completed',
            'output' => self::openaiOutput($step),
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2] + ($step['usage'] === 'detailed' ? ['input_tokens_details' => ['cached_tokens' => 1], 'output_tokens_details' => ['reasoning_tokens' => 1]] : []),
        ] + ($step['finish'] === 'incomplete' ? ['incomplete_details' => ['reason' => 'max_output_tokens']] : []);
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function openaiEvents(array $step): array
    {
        $events = [['type' => 'response.created', 'response' => ['id' => "resp_{$step['number']}", 'model' => 'model']]];

        foreach (self::openaiOutput($step) as $index => $item) {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => $item];

            if ($item['type'] === 'message' && isset($item['content'][0]['text'])) {
                foreach (str_split((string) $item['content'][0]['text'], $step['piece']) as $piece) {
                    $events[] = ['type' => 'response.output_text.delta', 'output_index' => $index, 'delta' => $piece];
                }

                $events[] = ['type' => 'response.output_text.done', 'output_index' => $index];
            }

            if ($item['type'] === 'reasoning') {
                $events[] = ['type' => 'response.reasoning_summary_text.delta', 'output_index' => $index, 'delta' => 'why'];
            }

            if ($item['type'] === 'function_call') {
                $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item['id'], 'arguments' => $item['arguments']];
            }

            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }

        if (! $step['no_ending']) {
            $response = self::openaiResponse($step);
            $events[] = ['type' => "response.{$response['status']}", 'response' => $response];
        }

        return $events;
    }

    // Gemini

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function geminiParts(array $step): array
    {
        $parts = [];

        if ($step['thinking']) {
            $parts[] = ['text' => 'why', 'thought' => true];
        }

        if ($step['text'] !== '') {
            $parts[] = ['text' => $step['text']];
        }

        foreach ($step['calls'] as $index => $call) {
            $part = ['functionCall' => self::withId($call, ['name' => $call['name'], 'args' => (object) self::arguments($call)])];

            $parts[] = $index === 0 ? $part + ['thoughtSignature' => "signed_{$step['number']}"] : $part;
        }

        return $parts;
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function geminiUsage(array $step): array
    {
        return ['promptTokenCount' => 4, 'candidatesTokenCount' => 2, 'totalTokenCount' => 7]
            + ($step['usage'] === 'detailed' ? ['thoughtsTokenCount' => 1] : []);
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function geminiCandidate(array $step): array
    {
        $candidate = ['content' => ['role' => 'model', 'parts' => self::geminiParts($step)], 'finishReason' => $step['finish'] ?? 'STOP', 'index' => 0];

        if ($step['no_choices']) {
            unset($candidate['content']);
        }

        if ($step['hosted']) {
            $candidate['groundingMetadata'] = [
                'searchEntryPoint' => ['renderedContent' => 'search'],
                'webSearchQueries' => ['q'],
                'groundingChunks' => [['web' => ['uri' => 'https://source.test', 'title' => 'Source']]],
                'groundingSupports' => [['segment' => ['startIndex' => 0, 'endIndex' => 2, 'text' => 'he'], 'groundingChunkIndices' => [0]]],
            ];
        }

        return $candidate;
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function geminiResponse(array $step): array
    {
        if ($step['refusal']) {
            return ['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => self::geminiUsage($step)];
        }

        return ['responseId' => "resp_{$step['number']}", 'modelVersion' => 'model', 'candidates' => [self::geminiCandidate($step)], 'usageMetadata' => self::geminiUsage($step)];
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function geminiEvents(array $step): array
    {
        $candidate = self::geminiCandidate($step);

        if ($step['calls_together']) {
            return [['modelVersion' => 'model', 'candidates' => [$candidate], 'usageMetadata' => self::geminiUsage($step)]];
        }

        $events = array_map(
            fn (array $part): array => ['modelVersion' => 'model', 'candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], 'index' => 0]]],
            self::geminiParts($step)
        );

        if (! $step['no_ending']) {
            $events[] = [
                'modelVersion' => 'model',
                'candidates' => [['content' => ['parts' => [['text' => '']]]] + $candidate],
            ] + ($step['usage_last'] ? [] : ['usageMetadata' => self::geminiUsage($step)]);
        }

        if ($step['usage_last']) {
            $events[] = ['modelVersion' => 'model', 'usageMetadata' => self::geminiUsage($step)];
        }

        return $events;
    }

    // Ollama

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function ollamaCalls(array $step): array
    {
        return array_map(
            fn (array $call): array => self::withId($call, ['function' => ['name' => $call['name'], 'arguments' => self::arguments($call)]]),
            $step['calls']
        );
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function ollamaEnding(array $step): array
    {
        return ['done' => true, 'done_reason' => $step['finish'] ?? 'stop']
            + ($step['usage'] === 'missing' ? [] : ['prompt_eval_count' => 4, 'eval_count' => 2]);
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function ollamaResponse(array $step): array
    {
        $message = ['role' => 'assistant', 'content' => $step['text'] === '' && $step['null_content'] ? null : $step['text']];

        if ($step['thinking']) {
            $message['thinking'] = 'why';
        }

        if ($step['calls'] !== [] || $step['empty_call_list']) {
            $message['tool_calls'] = self::ollamaCalls($step);
        }

        return ['model' => 'model', 'message' => $message] + self::ollamaEnding($step);
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function ollamaEvents(array $step): array
    {
        $message = fn (array $message): array => ['model' => 'model', 'message' => $message + ['role' => 'assistant', 'content' => ''], 'done' => false];
        $events = [];

        if ($step['thinking']) {
            $events[] = $message(['thinking' => 'why']);
        }

        foreach ($step['text'] === '' ? [] : str_split((string) $step['text'], $step['piece']) as $piece) {
            $events[] = $message(['content' => $piece]);
        }

        foreach (self::ollamaCalls($step) as $call) {
            $events[] = $message(['tool_calls' => [$call]]);
        }

        if (! $step['no_ending']) {
            $events[] = self::ollamaEnding($step) + $message([]);
        }

        return $events;
    }

    // The chat completions format, for every other provider

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function chatCalls(string $provider, array $step): array
    {
        return array_map(
            fn (array $call): array => self::withId(
                $provider === 'mistral' ? ['id' => (string) $call['id']] + $call : $call,
                ['type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => $call['arguments']]]
            ),
            $step['calls']
        );
    }

    /**
     * @param  Step  $step
     */
    protected static function chatFinishReason(array $step): string
    {
        return $step['finish'] ?? ($step['calls'] === [] ? 'stop' : 'tool_calls');
    }

    /**
     * @param  Step  $step
     * @return array<string, int|array<string, int>>
     */
    protected static function chatUsage(array $step): array
    {
        return ['prompt_tokens' => 4, 'completion_tokens' => 2, 'total_tokens' => 6]
            + ($step['usage'] === 'detailed' ? self::USAGE_DETAILS : []);
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function chatReasoning(string $provider, array $step): array
    {
        return match (true) {
            ! $step['thinking'], in_array($provider, ['mistral', 'perplexity'], true) => [],
            $provider === 'openrouter' => ['reasoning' => 'why', 'reasoning_details' => [['type' => 'reasoning.encrypted', 'data' => 'sealed', 'id' => "rd_{$step['number']}", 'index' => 0]]],
            default => ['reasoning_content' => 'why'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected static function chatExtras(string $provider): array
    {
        return $provider === 'perplexity'
            ? ['citations' => ['https://source.test'], 'search_results' => [['title' => 'Source', 'url' => 'https://source.test']]]
            : [];
    }

    /**
     * @param  Step  $step
     * @return array<string, mixed>
     */
    protected static function chatResponse(string $provider, array $step): array
    {
        $content = match (true) {
            $provider === 'mistral' && $step['thinking'] => self::mistralThinking($step),
            $provider === 'perplexity' && $step['thinking'] => "<think>why</think>{$step['text']}",
            $step['text'] === '' && $step['null_content'] => null,
            default => $step['text'],
        };

        $message = ['role' => 'assistant', 'content' => $content] + self::chatReasoning($provider, $step);

        if ($step['calls'] !== [] || $step['empty_call_list']) {
            $message['tool_calls'] = self::chatCalls($provider, $step);
        }

        if ($step['refusal'] && $provider === 'xai') {
            $message['refusal'] = 'no';
        }

        return [
            'id' => "resp_{$step['number']}",
            'model' => 'model',
            'choices' => $step['no_choices'] ? [] : [['index' => 0, 'finish_reason' => self::chatFinishReason($step), 'message' => $message]],
        ] + ($step['usage'] === 'missing' ? [] : ['usage' => self::chatUsage($step)]) + self::chatExtras($provider);
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function chatEvents(string $provider, array $step): array
    {
        $chunk = fn (array $delta, ?string $finishReason = null): array => [
            'id' => "resp_{$step['number']}",
            'model' => 'model',
            'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]],
        ] + self::chatExtras($provider);

        $events = [$chunk(['role' => 'assistant', 'content' => ''])];

        if ($provider === 'mistral' && $step['thinking']) {
            $events[] = $chunk(['content' => self::mistralThinking($step)]);
        } else {
            $reasoning = self::chatReasoning($provider, $step);

            if ($reasoning !== []) {
                $events[] = $chunk($reasoning);
            }

            foreach ($step['text'] === '' ? [] : str_split((string) $step['text'], $step['piece']) as $piece) {
                $events[] = $chunk(['content' => $piece]);
            }
        }

        $together = [];

        foreach (self::chatCalls($provider, $step) as $index => $call) {
            $position = $step['call_index'] ? ['index' => $index] : [];

            // Mistral sends a call in one piece.
            if ($step['calls_together'] || $provider === 'mistral') {
                $together[] = $position + $call;

                continue;
            }

            foreach (self::pieces((string) $call['function']['arguments'], $step) as $number => $piece) {
                $events[] = $chunk(['tool_calls' => [
                    $number === 0
                        ? $position + ['function' => ['arguments' => $piece] + $call['function']] + $call
                        : $position + ['function' => ['arguments' => $piece]],
                ]]);
            }
        }

        if ($together !== []) {
            $events[] = $chunk(['tool_calls' => $together]);
        }

        $usage = $step['usage'] === 'missing' ? [] : ['usage' => self::chatUsage($step)];

        if (! $step['no_ending']) {
            $events[] = $chunk([], self::chatFinishReason($step)) + ($step['usage_last'] ? [] : $usage + ($provider === 'groq' ? ['x_groq' => $usage] : []));
        }

        if ($step['usage_last'] && $usage !== []) {
            $events[] = ['id' => "resp_{$step['number']}", 'model' => 'model', 'choices' => []] + $usage;
        }

        if ($step['unknown_chunk']) {
            $events[] = ['something' => 'else'];
        }

        return $events;
    }

    /**
     * @param  Step  $step
     * @return array<int, array<string, mixed>>
     */
    protected static function mistralThinking(array $step): array
    {
        return [
            ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'why']]],
            ['type' => 'text', 'text' => $step['text']],
        ];
    }

    // Shared

    /**
     * @param  Step  $step
     * @return array<string, string>
     */
    protected static function headers(string $provider, array $step): array
    {
        $odd = $step['rate_limits'] === 'odd';

        return match (true) {
            $step['rate_limits'] === null => [],
            $provider === 'anthropic' => [
                'anthropic-ratelimit-requests-limit' => '100',
                'anthropic-ratelimit-requests-remaining' => '99',
                'anthropic-ratelimit-requests-reset' => $odd ? 'soon' : '2030-01-01T00:00:00Z',
            ],
            default => [
                $odd ? 'X-RateLimit-Limit-Requests' : 'x-ratelimit-limit-requests' => '100',
                $odd ? 'X-RateLimit-Remaining-Requests' : 'x-ratelimit-remaining-requests' => '99',
                $odd ? 'X-RateLimit-Reset-Requests' : 'x-ratelimit-reset-requests' => $odd ? 'soon' : '2m0s',
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $call
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected static function withId(array $call, array $values): array
    {
        return $call['id'] === null ? $values : ['id' => $call['id']] + $values;
    }

    /**
     * The arguments of a call for a provider that sends them decoded.
     *
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    protected static function arguments(array $call): array
    {
        return json_decode((string) $call['arguments'], true) ?? [];
    }

    /**
     * The arguments of a call as up to three pieces, of which any can be empty.
     *
     * @param  Step  $step
     * @return array<int, string>
     */
    protected static function pieces(string $arguments, array $step): array
    {
        [$first, $second] = $step['argument_cuts'];

        $pieces = [substr($arguments, 0, $first), substr($arguments, $first, $second)];

        if (strlen($arguments) > $first + $second) {
            $pieces[] = substr($arguments, $first + $second);
        }

        return $pieces;
    }

    protected static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
