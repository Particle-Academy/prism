<?php

declare(strict_types=1);

namespace Tests\Comparison;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Exception;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use LogicException;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Structured\PendingRequest as StructuredRequest;
use Prism\Prism\Text\PendingRequest as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;
use UnitEnum;

/**
 * Runs one scenario on the Prism that is loaded, and records everything a
 * caller, a tool and the provider can see of it.
 */
class Runner
{
    /** @var array<int, string> */
    protected array $toolsRun = [];

    /** @var array<int, string> */
    protected array $generatedIds = [];

    public function __construct(protected string $checkout)
    {
        // Tools have to run in this process, or their calls can't be recorded.
        config()->set('concurrency.default', 'sync');

        // Some times are counted from now.
        Carbon::setTestNow('2030-01-01 00:00:00');

        // Made-up keys and addresses, whatever the environment says.
        foreach (Scenario::PROVIDERS as $provider) {
            config()->set("prism.providers.{$provider}.api_key", 'made-up-key');
            config()->set("prism.providers.{$provider}.url", "https://{$provider}.test");
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public function run(array $scenario): array
    {
        $this->toolsRun = [];
        $this->generatedIds = [];

        $this->answerWith(array_map(
            fn (array $step): array => Replies::make($scenario['provider'], $scenario['mode'], $step),
            $scenario['steps']
        ));

        $response = null;
        $events = [];
        $exception = null;

        try {
            $request = $this->request($scenario);

            if ($request instanceof StructuredRequest) {
                $response = $request->asStructured();
            } elseif ($scenario['mode'] === 'text') {
                $response = $request->asText();
            } else {
                $this->read($request, $scenario['settings']['stop_reading_after'], $events);
            }
        } catch (Throwable $e) {
            $exception = $this->exception($e);
        }

        $requests = $this->requests();
        $events = $this->normalize($events);
        $normalized = $this->normalize($response);

        $record = [
            'case' => $scenario['case'],
            'settings' => $scenario['settings'],
            'size' => strlen((string) json_encode($scenario)),
            'exception' => $exception,
            'requests' => $requests,
            'tools' => $this->toolsRun,
            'events' => $events,
            'response' => $normalized,
            'ids' => $this->idPattern(),
        ];

        return $record + ['next_request' => $response === null ? null : $this->nextRequest(
            $scenario['provider'],
            $scenario['mode'] === 'text' ? $response->messages->all() : ($response->steps->last()->messages ?? []),
        )];
    }

    /**
     * @param  array<int, mixed>  $events
     */
    protected function read(TextRequest $request, ?int $stopAfter, array &$events): void
    {
        $read = 0;

        foreach ($request->asStream() as $event) {
            $events[] = $event;

            // Not counted, so that a change of this event alone doesn't move the point to stop.
            $read += $event instanceof StepStartEvent ? 0 : 1;

            if ($read === $stopAfter) {
                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    protected function request(array $scenario): TextRequest|StructuredRequest
    {
        ['settings' => $settings, 'options' => $options] = $scenario;

        $request = $scenario['mode'] === 'structured'
            ? Prism::structured()->withSchema(new ObjectSchema('answer', 'The answer', [new StringSchema('x', 'A value')], ['x']))
            : Prism::text();

        $request->using($scenario['provider'], 'model')->withMaxSteps($settings['max_steps']);

        $settings['resumed']
            ? $request->withMessages($this->history($scenario['history']))
            : $request->withPrompt('question');

        if ($settings['tools']) {
            $request->withTools($this->tools());
        }

        if ($settings['tool_choice'] !== null) {
            $anyIsSupported = ! in_array($scenario['provider'], ['deepseek', 'openrouter'], true);

            $request->withToolChoice($settings['tool_choice'] === 'any' && $anyIsSupported ? ToolChoice::Any : 'read');
        }

        if ($settings['throw_tool_errors']) {
            $request->withoutToolErrorHandling();
        }

        if (isset($options['system_prompt'])) {
            $request->withSystemPrompt('instructions');
        }

        if (isset($options['max_tokens'])) {
            $request->withMaxTokens($options['max_tokens']);
        }

        if (isset($options['temperature'])) {
            $request->usingTemperature($options['temperature']);
        }

        if (isset($options['top_p'])) {
            $request->usingTopP($options['top_p']);
        }

        if (isset($options['google_search'])) {
            $request->withProviderTools([new ProviderTool('google_search')]);
        }

        if (isset($options['provider_options'])) {
            $request->withProviderOptions($options['provider_options']);
        }

        return $request;
    }

    /**
     * @param  array<int, array<string, mixed>>  $turns
     * @return array<int, UserMessage|AssistantMessage|ToolResultMessage>
     */
    protected function history(array $turns): array
    {
        $messages = [new UserMessage('first question')];

        foreach ($turns as $turn) {
            $messages[] = new AssistantMessage($turn['text'], array_map(
                fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments']),
                $turn['calls']
            ));

            if ($turn['calls'] !== []) {
                $messages[] = new ToolResultMessage(array_map(
                    fn (array $call): ToolResult => new ToolResult($call['id'], $call['name'], is_array($call['arguments']) ? $call['arguments'] : ['p' => 'v'], $call['result']),
                    $turn['calls']
                ));
            }

            if ($turn['question']) {
                $messages[] = new UserMessage('next question');
            }
        }

        return $messages;
    }

    /**
     * @return array<int, \Prism\Prism\Tool>
     */
    protected function tools(): array
    {
        return [
            $this->tool('read', fn (): string => 'read it'),
            $this->tool('write', fn (): string => 'written'),
            $this->tool('search', fn (): string => 'found it')->concurrent(),
            $this->tool('search_fail', fn () => throw new Exception('not found'))->concurrent(),
            $this->tool('fail', fn () => throw new Exception('failed')),
            $this->tool('crash', fn () => throw new LogicException('crashed'))->withoutErrorHandling(),
        ];
    }

    protected function tool(string $name, Closure $answer): \Prism\Prism\Tool
    {
        return Tool::as($name)
            ->for("The {$name} tool")
            ->withStringParameter('p', 'A value', required: false)
            ->using(function (string $p = '') use ($name, $answer): string {
                $this->toolsRun[] = "{$name}({$p})";

                return $answer();
            });
    }

    /**
     * Every request gets one of these answers. There is no way past them: a
     * request that no fake answers throws, and so does one after the last answer.
     *
     * @param  array<int, array{body: string, status: int, headers: array<string, string>}>  $replies
     */
    protected function answerWith(array $replies): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();

        $sequence = Http::sequence();

        foreach ($replies as $reply) {
            $sequence->push($reply['body'], $reply['status'], $reply['headers']);
        }

        $sequence->whenEmpty(Http::response('no answer left', 599));

        Http::fake(['*' => $sequence]);
    }

    /**
     * @return array<int, mixed>
     */
    protected function requests(): array
    {
        return Http::recorded()
            ->map(fn (array $pair): mixed => $this->normalize(['url' => $pair[0]->url(), 'body' => $pair[0]->data()]))
            ->values()
            ->all();
    }

    /**
     * What goes to the provider when the conversation continues from the response.
     *
     * @param  array<int, mixed>  $messages
     * @return array<string, mixed>
     */
    protected function nextRequest(string $provider, array $messages): array
    {
        $this->answerWith([]);

        try {
            Prism::text()
                ->using($provider, 'model')
                ->withMessages([...$messages, new UserMessage('and now?')])
                ->asText();
        } catch (Throwable $e) {
            return ['exception' => $this->exception($e), 'requests' => $this->requests()];
        }

        return ['exception' => null, 'requests' => $this->requests()];
    }

    /**
     * @return array{class: string, message: string}
     */
    protected function exception(Throwable $e): array
    {
        // PHP names the file that made a wrong call, which is in another folder for each checkout.
        $message = (string) preg_replace('/, called in .*/s', '', $e->getMessage());

        return [
            'class' => $e::class,
            'message' => substr(str_replace([$this->checkout, str_replace('/', '\\', $this->checkout)], '', $message), 0, 500),
        ];
    }

    /**
     * Turns objects into arrays, and replaces what is different on every run.
     */
    protected function normalize(mixed $value, string $key = ''): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if ($value instanceof UnitEnum) {
            return $value instanceof BackedEnum ? $value->value : $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_RFC3339_EXTENDED);
        }

        if ($value instanceof Closure) {
            return 'a closure';
        }

        if (is_object($value)) {
            $properties = ['@type' => class_basename($value)];

            foreach ((array) $value as $name => $property) {
                $properties[preg_replace('/^\0.*\0/', '', (string) $name)] = $property;
            }

            unset($properties['timestamp']);

            // The id of an event itself is always a new one.
            if (str_ends_with((string) $properties['@type'], 'Event')) {
                unset($properties['id']);
            }

            $value = $properties;
        }

        if (is_array($value)) {
            foreach ($value as $name => $item) {
                $value[$name] = $this->normalize($item, (string) $name);
            }

            return $value;
        }

        // Prism's own ids are ULIDs, with or without a prefix. Laravel makes some of eight characters.
        if (is_string($value) && (preg_match('/^(\w*_)?[0-9A-Za-z]{26}$/', $value) || ($key === 'id' && preg_match('/^[A-Za-z0-9]{8}$/', $value)))) {
            $this->generatedIds[] = $value;

            return 'a generated id';
        }

        return $value;
    }

    /**
     * Which of the generated ids are equal: [0, 1, 0] when the third is the first.
     *
     * @return array<int, int>
     */
    protected function idPattern(): array
    {
        $seen = [];

        return array_map(function (string $id) use (&$seen): int {
            $seen[$id] ??= count($seen);

            return $seen[$id];
        }, $this->generatedIds);
    }
}
