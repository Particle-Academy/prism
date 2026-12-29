<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismInvalidStreamDeadlineException;
use Prism\Prism\Exceptions\PrismUnwritableRequest;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Handlers\Stream as AnthropicStream;
use Prism\Prism\Providers\Azure\Handlers\Stream as AzureStream;
use Prism\Prism\Providers\Azure\Handlers\Structured as AzureStructured;
use Prism\Prism\Providers\DeepSeek\Handlers\Stream as DeepSeekStream;
use Prism\Prism\Providers\DeepSeek\Handlers\Structured as DeepSeekStructured;
use Prism\Prism\Providers\Gemini\Handlers\Stream as GeminiStream;
use Prism\Prism\Providers\Groq\Handlers\Stream as GroqStream;
use Prism\Prism\Providers\Groq\Handlers\Structured as GroqStructured;
use Prism\Prism\Providers\Mistral\Handlers\Stream as MistralStream;
use Prism\Prism\Providers\Ollama\Handlers\Stream as OllamaStream;
use Prism\Prism\Providers\Ollama\Handlers\Structured as OllamaStructured;
use Prism\Prism\Providers\OpenAI\Handlers\ChatCompletions\Stream as OpenAIChatStream;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAIStream;
use Prism\Prism\Providers\OpenRouter\Handlers\Stream as OpenRouterStream;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Qwen\Handlers\Stream as QwenStream;
use Prism\Prism\Providers\Qwen\Handlers\Structured as QwenStructured;
use Prism\Prism\Providers\Requesty\Handlers\Stream as RequestyStream;
use Prism\Prism\Providers\Vertex\Handlers\Stream as VertexStream;
use Prism\Prism\Providers\XAI\Handlers\Stream as XAIStream;
use Prism\Prism\Providers\XAI\Handlers\Structured as XAIStructured;
use Prism\Prism\Providers\Z\Handlers\Stream as ZStream;
use Prism\Prism\Providers\Z\Handlers\Structured as ZStructured;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// A request that its own building refuses is refused before an approved tool
// runs, with the same error, however often the conversation is sent. A request
// that is accepted runs the tool once.

/** The ways in which each provider resolves approvals. */
const REFUSED_WAYS = [
    'azure' => ['text', 'stream'], 'deepseek' => ['text', 'stream'], 'gemini' => ['text', 'stream', 'structured'], 'groq' => ['text', 'stream'],
    'mistral' => ['text', 'stream', 'structured'], 'ollama' => ['text', 'stream'], 'openrouter' => ['text', 'stream', 'structured'], 'qwen' => ['text', 'stream'],
    'requesty' => ['text', 'stream', 'structured'], 'vertex' => ['text', 'stream', 'structured'], 'xai' => ['text', 'stream'], 'z' => ['text', 'stream'],
];

/** The error of each choice that a provider does not take. */
const REFUSED_CHOICES = [
    'deepseek' => ['none' => [InvalidArgumentException::class, 'Invalid tool choice'], 'any' => [InvalidArgumentException::class, 'Invalid tool choice']],
    'groq' => ['none' => [PrismException::class, 'Invalid tool choice']],
    'openrouter' => ['none' => [InvalidArgumentException::class, 'Invalid tool choice'], 'any' => [InvalidArgumentException::class, 'Invalid tool choice']],
    'qwen' => [
        'none' => [InvalidArgumentException::class, 'Invalid tool choice for Qwen. Only "auto" and "none" are supported.'],
        'any' => [InvalidArgumentException::class, 'Invalid tool choice for Qwen. Only "auto" and "none" are supported.'],
        'a name' => [InvalidArgumentException::class, 'Qwen does not support forcing a specific tool. Only "auto" and "none" are supported.'],
    ],
    'requesty' => ['none' => [InvalidArgumentException::class, 'Invalid tool choice'], 'any' => [InvalidArgumentException::class, 'Invalid tool choice']],
    'xai' => ['none' => [InvalidArgumentException::class, 'Invalid tool choice']],
    'z' => ['none' => [InvalidArgumentException::class, 'Invalid tool choice']],
];

const REFUSED_STRICT = 'Strict tool [find] has optional parameters [q]. This provider requires every property to be required. Make them required (nullable if needed) or turn strict off.';
const REFUSED_DEADLINE = 'must be a number of seconds from 0.001 to 86400, or zero to turn the total stream deadline off.';

/** Every stream handler that resolves approvals; one of them is the Chat Completions format of OpenAI. */
const REFUSED_STREAMS = [
    'anthropic' => AnthropicStream::class, 'azure' => AzureStream::class, 'deepseek' => DeepSeekStream::class, 'gemini' => GeminiStream::class, 'groq' => GroqStream::class,
    'mistral' => MistralStream::class, 'ollama' => OllamaStream::class, 'openai' => OpenAIStream::class, 'openai chat' => OpenAIChatStream::class, 'openrouter' => OpenRouterStream::class,
    'qwen' => QwenStream::class, 'requesty' => RequestyStream::class, 'vertex' => VertexStream::class, 'xai' => XAIStream::class, 'z' => ZStream::class,
];

/** Those that end a stream without an error when no step is allowed. */
const REFUSED_NOT_COUNTED = ['anthropic', 'openai', 'openrouter', 'requesty'];

const REFUSED_NO_STEP = 'Maximum tool call chain depth exceeded';

/** A key that is found wherever it stands. */
const REFUSED_KEY = 'REFUSED-MARKED-KEY';

/** A stream handler of an application that changes nothing. */
class RefusedOwnStream extends GroqStream {}

/** One that reads the reply in its own way and counts no steps. */
class RefusedOwnReading extends GroqStream
{
    protected function processStream(Response $response, TextRequest $request, int $depth = 0): Generator
    {
        yield from [];
    }
}

/** A provider of an application that creates such a handler. */
class RefusedOwnProvider extends Provider
{
    use InitializesClient;

    /** @param  class-string<GroqStream>  $handler */
    public function __construct(private readonly string $handler) {}

    public function stream(TextRequest $request): Generator
    {
        return (new $this->handler($this->baseClient()->withOptions($request->clientOptions())->baseUrl('https://own.test')))->handle($request);
    }
}

/** A schema of an application with a field that is no list of rules. */
class RefusedOwnSchema implements Schema
{
    public function name(): string
    {
        return 'own';
    }

    public function toArray(): array
    {
        return ['type' => 'object', 'properties' => ['a' => true]];
    }
}

function refusedChoice(string $choice): string|ToolChoice
{
    return match ($choice) {
        'none' => ToolChoice::None,
        'any' => ToolChoice::Any,
        'auto' => ToolChoice::Auto,
        default => 'pay',
    };
}

/** One reply that ends the conversation. */
function refusedReply(string $provider, bool $stream): string
{
    $text = '{"a":"done"}';
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));

    if ($provider === 'anthropic' && ! $stream) {
        return (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'usage' => $usage, 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]]);
    }

    if ($provider === 'anthropic') {
        return $sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'usage' => $usage]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => $usage],
            ['type' => 'message_stop'],
        ]);
    }

    if ($provider === 'openai') {
        $said = ['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
        $reply = ['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => [$said], 'usage' => $usage];

        return $stream ? $sse([
            ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
            ['type' => 'response.completed', 'response' => $reply],
        ]) : (string) json_encode($reply);
    }

    if ($provider === 'ollama') {
        return json_encode(['model' => 'm', 'created_at' => '2025-01-01T00:00:00Z', 'message' => ['role' => 'assistant', 'content' => $text], 'done_reason' => 'stop', 'done' => true, 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";
    }

    if ($provider === 'gemini' || $provider === 'vertex') {
        $body = json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);

        return $stream ? "data: {$body}\n\n" : $body;
    }

    $qwen = $provider === 'qwen';
    $said = ['role' => 'assistant', 'content' => $text];
    $wrap = fn (string $key, array $message, ?string $finish): string => (string) json_encode($qwen
        ? ['output' => ['choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'request_id' => 'r']
        : ['id' => 'c', 'model' => 'm', 'choices' => [['index' => 0, $key => $message, 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

    return $stream
        ? 'data: '.$wrap('delta', $said, null)."\n\ndata: ".$wrap('delta', ['content' => ''], 'stop')."\n\n".($qwen ? '' : "data: [DONE]\n\n")
        : $wrap('message', $said, 'stop');
}

/** Collects the body of every request that goes out. Once in a test: the first server answers. @return ArrayObject<int, string> */
function refusedServer(string $provider, string $way): ArrayObject
{
    foreach ([...array_keys(REFUSED_WAYS), 'openai', 'anthropic'] as $name) {
        config()->set("prism.providers.{$name}.api_key", config('refused.key', 'k'));
    }

    config()->set('prism.providers.azure.url', config('refused.azure_url', 'https://example.openai.azure.com/openai/deployments/m'));
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');

    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $provider, $way) {
        $bodies[] = $request->body();

        return Http::response(refusedReply($provider, $way === 'stream'), 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });

    return $bodies;
}

/**
 * Sends one conversation with an approved call once for each change, and
 * counts after each send how often the tool ran and what went out so far.
 * Every request starts from the same stored messages.
 *
 * @param  list<Closure>  $changes  each changes the request before it is sent
 * @param  list<\Prism\Prism\Tool>  $others  tools beside the approved one
 * @return list<array{ran: int, sent: int, events: int, error: ?Throwable}>
 */
function refusedPlay(string $provider, string $way, array $changes, array $others = [], bool $approved = true, ?Schema $schema = null): array
{
    $bodies = refusedServer($provider, $way);
    $ran = new ArrayObject;
    $pay = Tool::as('pay')->for('p')->withStringParameter('to', 'to')->requiresApproval()->using(function (string $to) use ($ran): string {
        $ran[] = $to;

        return "paid {$to}";
    });
    $call = $provider === 'openai' ? new ToolCall('fc_1', 'pay', ['to' => 'Bob'], 'call_1') : new ToolCall('call_1', 'pay', ['to' => 'Bob']);
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [$call], [], [new ToolApprovalRequest('apr_1', $call->id)]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', $approved, $approved ? null : 'no')]),
    ];
    $seen = [];

    foreach ($changes as $change) {
        $request = $way === 'structured'
            ? Prism::structured()->withSchema($schema ?? new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
            : Prism::text();
        $request = $request->using($provider === 'openai chat' ? 'openai' : $provider, 'm')->withTools([$pay, ...$others])->withMaxSteps(3)->withMessages($messages);
        $change($request);
        $events = 0;
        $error = null;

        try {
            if ($way === 'stream') {
                foreach ($request->asStream() as $event) {
                    $events++;
                }
            } elseif ($way === 'structured') {
                $request->asStructured();
            } else {
                $request->asText();
            }
        } catch (Throwable $exception) {
            $error = $exception;
        }

        $seen[] = ['ran' => count($ran), 'sent' => count($bodies), 'events' => $events, 'error' => $error];
    }

    if (count($ran) > 0) {
        expect($ran->getArrayCopy())->toBe(['Bob'])->and($bodies[0] ?? '')->toContain('paid Bob');
    }

    return $seen;
}

/** Nothing ran, nothing went out, no event was given, and this is the error. */
function refusedIsRefused(array $seen, string $class, ?string $message = null): void
{
    expect([$seen['ran'], $seen['sent'], $seen['events']])->toBe([0, 0, 0], "ran {$seen['ran']}, sent {$seen['sent']}, events {$seen['events']}")
        ->and($seen['error'] instanceof Throwable ? $seen['error']::class : null)->toBe($class, (string) $seen['error']?->getMessage());

    if ($message !== null) {
        expect($seen['error']->getMessage())->toBe($message);
    }
}

/** The same, with the error PHP gives for the field of RefusedOwnSchema that is no list of rules, from the map that reads the fields. */
function refusedIsOfTheSchema(array $seen): void
{
    refusedIsRefused($seen, TypeError::class);

    expect($seen['error']->getMessage())->toContain('Gemini\Maps\SchemaMap::')
        ->and($seen['error']->getMessage())->toContain('Argument #1 ($property) must be of type array')
        ->and(array_column($seen['error']->getTrace(), 'function'))->toContain('normalizeProperties');
}

/** The tool ran once and the request went out. Mistral sends a structured request with tools first and with the schema then. */
function refusedIsSent(array $seen, string $provider, string $way): void
{
    expect($seen['error'])->toBeNull((string) $seen['error']?->getMessage())
        ->and([$seen['ran'], $seen['sent']])->toBe([1, $provider === 'mistral' && $way === 'structured' ? 2 : 1]);
}

/** @return iterable<string, array{string, string, string}> */
function refusedChoiceCases(bool $refused): iterable
{
    foreach (REFUSED_WAYS as $provider => $ways) {
        foreach ($ways as $way) {
            foreach (['auto', 'any', 'none', 'a name'] as $choice) {
                if (isset(REFUSED_CHOICES[$provider][$choice]) === $refused) {
                    yield "{$provider}, {$way}, {$choice}" => [$provider, $way, $choice];
                }
            }
        }
    }
}

/** @param  list<string>|null  $providers  @return iterable<string, array{string, string}> */
function refusedWays(?array $providers = null): iterable
{
    foreach (REFUSED_WAYS as $provider => $ways) {
        foreach ($providers === null || in_array($provider, $providers, true) ? $ways : [] as $way) {
            yield "{$provider}, {$way}" => [$provider, $way];
        }
    }
}

it('runs no approved tool for a tool choice the provider does not take, on any try, and runs it once after the choice is changed', function (string $provider, string $way, string $choice): void {
    $refused = fn ($request) => $request->withToolChoice(refusedChoice($choice));
    $seen = refusedPlay($provider, $way, [$refused, $refused, fn ($request) => $request->withToolChoice(ToolChoice::Auto)]);

    refusedIsRefused($seen[0], ...REFUSED_CHOICES[$provider][$choice]);
    refusedIsRefused($seen[1], ...REFUSED_CHOICES[$provider][$choice]);
    refusedIsSent($seen[2], $provider, $way);
})->with(fn (): iterable => refusedChoiceCases(true));

it('runs an approved tool once for a tool choice the provider takes', function (string $provider, string $way, string $choice): void {
    refusedIsSent(refusedPlay($provider, $way, [fn ($request) => $request->withToolChoice(refusedChoice($choice))])[0], $provider, $way);
})->with(fn (): iterable => refusedChoiceCases(false));

it('fails as it always has for such a choice where no approved tool runs', function (string $provider, string $way, string $choice): void {
    $seen = refusedPlay($provider, $way, [fn ($request) => $request->withToolChoice(refusedChoice($choice))], approved: false)[0];

    // The denial is reported in a stream before the request is built.
    expect([$seen['ran'], $seen['sent'], $seen['events']])->toBe([0, 0, $way === 'stream' ? 1 : 0])
        ->and([$seen['error']::class, $seen['error']->getMessage()])->toBe(REFUSED_CHOICES[$provider][$choice]);
})->with(fn (): iterable => refusedChoiceCases(true));

it('sends a structured request without the tools and the tool choice where the provider gets neither, and the check does not refuse it', function (string $provider, string $handler): void {
    $bodies = refusedServer($provider, 'structured');
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q')->using(fn (): string => 'found');
    $request = Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
        ->using($provider, 'm')->withTools([$find])->withToolChoice(ToolChoice::None)->withMessages([new UserMessage('go')]);

    ReplayPreflight::check($handler, $request->toRequest());

    expect($request->asStructured()->text)->toBe('{"a":"done"}')
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('"go"')
        ->and($bodies[0])->not->toContain('tool_choice')
        ->and($bodies[0])->not->toContain('"tools"')
        ->and($bodies[0])->not->toContain('find');
})->with([
    ['azure', AzureStructured::class], ['deepseek', DeepSeekStructured::class], ['groq', GroqStructured::class], ['ollama', OllamaStructured::class],
    ['qwen', QwenStructured::class], ['xai', XAIStructured::class], ['z', ZStructured::class],
]);

it('runs no approved tool beside a strict tool with an optional parameter where every one must be required', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q', required: false)->withProviderOptions(['strict' => true])->using(fn (): string => 'found');
    $seen = refusedPlay($provider, $way, [fn (): null => null, fn (): null => null, fn () => $find->withProviderOptions(['strict' => false])], [$find]);

    refusedIsRefused($seen[0], PrismException::class, REFUSED_STRICT);
    refusedIsRefused($seen[1], PrismException::class, REFUSED_STRICT);
    refusedIsSent($seen[2], $provider, $way);
})->with(fn (): iterable => refusedWays(['azure', 'deepseek']));

it('runs an approved tool once beside a strict tool that the provider takes', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q', required: in_array($provider, ['azure', 'deepseek'], true))->withProviderOptions(['strict' => true])->using(fn (): string => 'found');

    refusedIsSent(refusedPlay($provider, $way, [fn (): null => null], [$find])[0], $provider, $way);
})->with(fn (): iterable => refusedWays());

it('runs no approved tool beside a parameter whose schema cannot be turned into the format of Gemini', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withParameter(new RefusedOwnSchema)->using(fn (): string => 'found');
    $seen = refusedPlay($provider, $way, [fn (): null => null, fn (): null => null], [$find]);

    refusedIsOfTheSchema($seen[0]);
    refusedIsOfTheSchema($seen[1]);
})->with(fn (): iterable => refusedWays(['gemini', 'vertex']));

it('runs no approved tool for a response schema that Vertex cannot be sent', function (): void {
    refusedIsOfTheSchema(refusedPlay('vertex', 'structured', [fn (): null => null], schema: new RefusedOwnSchema)[0]);
});

it('runs an approved tool once for the same response schema on Gemini, which is sent it as it is', function (): void {
    refusedIsSent(refusedPlay('gemini', 'structured', [fn (): null => null], schema: new RefusedOwnSchema)[0], 'gemini', 'structured');
});

it('runs no approved tool for a stream whose deadline is no number of seconds', function (string $provider): void {
    $refused = fn ($request) => $request->withClientOptions(['stream_deadline' => -1]);
    $seen = refusedPlay($provider, 'stream', [$refused, $refused]);

    refusedIsRefused($seen[0], PrismInvalidStreamDeadlineException::class, 'The stream_deadline client option '.REFUSED_DEADLINE);
    refusedIsRefused($seen[1], PrismInvalidStreamDeadlineException::class, 'The stream_deadline client option '.REFUSED_DEADLINE);
})->with(array_keys(REFUSED_STREAMS));

it('runs an approved tool once in a stream when the deadline can be used', function (string $provider): void {
    config()->set('prism.stream_deadline', 'soon');

    $seen = refusedPlay($provider, 'stream', [fn (): null => null, fn ($request) => $request->withClientOptions(['stream_deadline' => 60])]);

    refusedIsRefused($seen[0], PrismInvalidStreamDeadlineException::class, 'The prism.stream_deadline config value '.REFUSED_DEADLINE);
    refusedIsSent($seen[1], $provider, 'stream');
})->with(array_keys(REFUSED_STREAMS));

it('reads no stream deadline for a request that is not streamed', function (string $provider, string $way): void {
    config()->set('prism.stream_deadline', 'soon');

    refusedIsSent(refusedPlay($provider, $way, [fn (): null => null])[0], $provider, $way);
})->with(fn (): iterable => array_filter(iterator_to_array(refusedWays()), fn (array $case): bool => $case[1] !== 'stream'));

it('runs no approved tool in a stream that allows no step where the handler counts the first one, and runs it once with a step', function (string $provider): void {
    $refused = fn ($request) => $request->withMaxSteps(0);
    $seen = refusedPlay($provider, 'stream', [$refused, $refused, fn ($request) => $request->withMaxSteps(1)]);

    refusedIsRefused($seen[0], PrismException::class, REFUSED_NO_STEP);
    refusedIsRefused($seen[1], PrismException::class, REFUSED_NO_STEP);
    refusedIsSent($seen[2], $provider, 'stream');
})->with(array_values(array_diff(array_keys(REFUSED_STREAMS), REFUSED_NOT_COUNTED)));

it('runs no approved tool in a stream of Azure v1 that allows no step', function (): void {
    config()->set('refused.azure_url', 'https://example.openai.azure.com/openai/v1');

    refusedIsRefused(refusedPlay('azure', 'stream', [fn ($request) => $request->withMaxSteps(0)])[0], PrismException::class, REFUSED_NO_STEP);
});

it('runs an approved tool once in a stream that allows no step where the handler does not count the first one', function (string $provider): void {
    refusedIsSent(refusedPlay($provider, 'stream', [fn ($request) => $request->withMaxSteps(0)])[0], $provider, 'stream');
})->with(REFUSED_NOT_COUNTED);

it('runs an approved tool once in a request that allows no step and is not streamed', function (string $provider, string $way): void {
    refusedIsSent(refusedPlay($provider, $way, [fn ($request) => $request->withMaxSteps(0)])[0], $provider, $way);
})->with(fn (): iterable => [
    ...array_filter(iterator_to_array(refusedWays()), fn (array $case): bool => $case[1] !== 'stream'),
    'anthropic, text' => ['anthropic', 'text'], 'anthropic, structured' => ['anthropic', 'structured'],
    'openai, text' => ['openai', 'text'], 'openai, structured' => ['openai', 'structured'], 'openai chat, text' => ['openai chat', 'text'],
]);

it('sends a stream that allows no step, and fails as it always has, where no approved tool runs', function (string $provider): void {
    $seen = refusedPlay($provider, 'stream', [fn ($request) => $request->withMaxSteps(0)], approved: false)[0];

    expect([$seen['ran'], $seen['sent'], $seen['events']])->toBe([0, 1, 1])
        ->and([$seen['error']::class, $seen['error']->getMessage()])->toBe([PrismException::class, REFUSED_NO_STEP]);
})->with(array_values(array_diff(array_keys(REFUSED_STREAMS), REFUSED_NOT_COUNTED)));

it('names every stream handler that counts the first step', function (): void {
    $counting = array_values(array_diff_key(REFUSED_STREAMS, array_flip(REFUSED_NOT_COUNTED)));

    expect(ReplayPreflight::COUNT_THE_FIRST_STEP)->toEqualCanonicalizing($counting);
});

it('checks a stream handler of an application that extends one of ours', function (): void {
    app(PrismManager::class)->extend('own', fn (): Provider => new RefusedOwnProvider(RefusedOwnStream::class));

    $seen = refusedPlay('own', 'stream', [
        fn ($request) => $request->withMaxSteps(0),
        fn ($request) => $request->withClientOptions(['stream_deadline' => -1]),
        fn (): null => null,
    ]);

    refusedIsRefused($seen[0], PrismException::class, REFUSED_NO_STEP);
    refusedIsRefused($seen[1], PrismInvalidStreamDeadlineException::class, 'The stream_deadline client option '.REFUSED_DEADLINE);
    refusedIsSent($seen[2], 'own', 'stream');
});

it('leaves the steps to a stream handler of an application that reads the reply itself', function (): void {
    app(PrismManager::class)->extend('own', fn (): Provider => new RefusedOwnProvider(RefusedOwnReading::class));

    refusedIsSent(refusedPlay('own', 'stream', [fn ($request) => $request->withMaxSteps(0)])[0], 'own', 'stream');
});

/** Whether a value holds the marked key, in its arrays and objects too. */
function refusedHolds(mixed $value, SplObjectStorage $seen = new SplObjectStorage): bool
{
    if (is_string($value)) {
        return str_contains($value, REFUSED_KEY);
    }

    if (is_object($value)) {
        // What a closure or a hidden argument holds is in no trace.
        if ($value instanceof Closure || $value instanceof SensitiveParameterValue || isset($seen[$value])) {
            return false;
        }

        $seen[$value] = true;
        $value = (array) $value;
    }

    foreach (is_array($value) ? $value : [] as $name => $one) {
        if (refusedHolds($name, $seen) || refusedHolds($one, $seen)) {
            return true;
        }
    }

    return false;
}

/**
 * The methods in the traces of an error, and of every error before it, that
 * have the marked key in an argument. What called the test is left out: it
 * holds the test itself and with it the configuration.
 *
 * @param  int  $outer  how many calls stand above what the test called
 * @return list<string>
 */
function refusedTraceHolds(?Throwable $error, int $outer): array
{
    $holds = [];

    for ($each = $error; $each instanceof Throwable; $each = $each->getPrevious()) {
        foreach (array_slice($each->getTrace(), 0, max(0, count($each->getTrace()) - $outer)) as $frame) {
            if (refusedHolds($frame['args'] ?? [])) {
                $holds[] = $frame['function'];
            }
        }
    }

    return $holds;
}

/** What the closure throws. */
function refusedThrown(Closure $do): ?Throwable
{
    try {
        $do();
    } catch (Throwable $error) {
        return $error;
    }

    return null;
}

function refusedUnmarked(mixed $value): never
{
    throw new RuntimeException('unmarked');
}

function refusedMarked(#[SensitiveParameter] mixed $value): never
{
    throw new RuntimeException('marked');
}

/** Changes a request so that it is refused in one of five ways. */
function refusedMadeWrong(object $request, string $provider, string $how): void
{
    if ($how === 'a deadline') {
        $request->withClientOptions(['stream_deadline' => -1]);
    } elseif ($how === 'no step') {
        $request->withMaxSteps(0);
    } elseif ($how === 'a tool choice') {
        $request->withToolChoice(ToolChoice::None);
    } else {
        // One id names two calls, and the first of them has two results; or a text is no UTF-8.
        [$id, $callId] = $provider === 'openai' ? ['fc_1', 'call_1'] : ['call_1', null];
        $look = fn (string $text): ToolResultMessage => new ToolResultMessage([new ToolResult($id, 'look', ['to' => 'Al'], $text, $callId)]);
        $request->withMessages([
            new UserMessage($how === 'a text' ? "caf\xE9" : 'go'),
            ...($how === 'a text' ? [] : [new AssistantMessage('', [new ToolCall($id, 'look', ['to' => 'Al'], $callId)]), $look('seen'), $look('seen again')]),
            new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => 'Bob'], $callId)], [], [new ToolApprovalRequest('apr_1', $id)]),
            new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]),
        ]);
    }
}

const REFUSED_WRONG = [
    'a deadline' => PrismInvalidStreamDeadlineException::class, 'no step' => PrismException::class,
    'a tool choice' => PrismException::class, 'a repeated id' => PrismDuplicateToolCallId::class,
    'a text' => PrismUnwritableRequest::class,
];

describe('the key of the client', function (): void {
    beforeEach(function (): void {
        // On, an error holds no arguments at all.
        $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');
        config()->set('refused.key', REFUSED_KEY);
    });

    afterEach(function (): void {
        ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
    });

    it('is in no argument of the trace when a request is refused before a tool runs', function (string $provider, string $header, string $sent, string $how): void {
        $outer = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        $seen = refusedPlay($provider, 'stream', [fn (object $request) => refusedMadeWrong($request, $provider, $how), fn (): null => null]);

        refusedIsRefused($seen[0], REFUSED_WRONG[$how]);
        refusedIsSent($seen[1], $provider, 'stream');

        // The client had the key, and the check was asked. A repeated id is told in an error made after it.
        expect(Http::recorded(fn (SentRequest $request): bool => $request->hasHeader($header, $sent)))->toHaveCount(1)
            ->and(array_column($seen[0]['error']->getTrace(), 'function'))->toContain($how === 'a repeated id' ? 'forWaitingCall' : 'check')
            ->and(refusedTraceHolds($seen[0]['error'], $outer))->toBe([]);
    })->with([
        'openai, a deadline' => ['openai', 'Authorization', 'Bearer '.REFUSED_KEY, 'a deadline'],
        'openai, a repeated id' => ['openai', 'Authorization', 'Bearer '.REFUSED_KEY, 'a repeated id'],
        'openai, a text' => ['openai', 'Authorization', 'Bearer '.REFUSED_KEY, 'a text'],
        'openai chat, a deadline' => ['openai chat', 'Authorization', 'Bearer '.REFUSED_KEY, 'a deadline'],
        'openai chat, no step' => ['openai chat', 'Authorization', 'Bearer '.REFUSED_KEY, 'no step'],
        'anthropic, a deadline' => ['anthropic', 'x-api-key', REFUSED_KEY, 'a deadline'],
        'anthropic, a repeated id' => ['anthropic', 'x-api-key', REFUSED_KEY, 'a repeated id'],
        'anthropic, a text' => ['anthropic', 'x-api-key', REFUSED_KEY, 'a text'],
        'groq, a tool choice' => ['groq', 'Authorization', 'Bearer '.REFUSED_KEY, 'a tool choice'],
    ]);

    // Azure v1 opens its stream without the HTTP client, so nothing is sent here.
    it('is in no argument of the trace when a stream of Azure v1 is refused', function (string $how, bool $approved, string $asked): void {
        config()->set('refused.azure_url', 'https://example.openai.azure.com/openai/v1');
        $outer = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        $seen = refusedPlay('azure', 'stream', [fn (object $request) => refusedMadeWrong($request, 'azure', $how)], approved: $approved)[0];

        expect([$seen['ran'], $seen['sent']])->toBe([0, 0])
            ->and($seen['error'] instanceof Throwable ? $seen['error']::class : null)->toBe(REFUSED_WRONG[$how])
            ->and(array_column($seen['error']->getTrace(), 'function'))->toContain($asked)
            ->and(refusedTraceHolds($seen['error'], $outer))->toBe([]);
    })->with([
        'a deadline' => ['a deadline', true, 'check'],
        'no step' => ['no step', true, 'check'],
        'a repeated id' => ['a repeated id', true, 'forWaitingCall'],
        'a text' => ['a text', true, 'check'],
        'a deadline where no approved tool runs' => ['a deadline', false, 'fromOptions'],
    ]);

    it('is in no argument of the trace when the whole options are given', function (Closure $call): void {
        $options = ['headers' => ['Authorization' => 'Bearer '.REFUSED_KEY], StreamDeadline::DEFAULT_TIMEOUT_OPTION => 30, StreamDeadline::OPTION => -1];
        $outer = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        $error = refusedThrown(fn () => $call($options));

        // The closure of this test takes the options too, and is no part of the package.
        expect($error)->toBeInstanceOf(PrismInvalidStreamDeadlineException::class)
            ->and(array_filter(refusedTraceHolds($error, $outer), fn (string $name): bool => ! str_contains($name, '{closure')))->toBe([]);
    })->with([
        'the check' => [fn (array $options) => ReplayPreflight::check(GroqStream::class, Prism::text()->using('groq', 'm')->withPrompt('go')->toRequest(), true, $options)],
        'the deadline' => [fn (array $options): ?StreamDeadline => StreamDeadline::fromOptions($options)],
        'its seconds' => [fn (array $options): ?float => StreamDeadline::secondsFrom($options)],
    ]);

    it('would be found in an argument without the attribute, in an error before it too', function (): void {
        $outer = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        $nested = ['headers' => ['Authorization' => 'Bearer '.REFUSED_KEY]];
        $unmarked = refusedThrown(fn () => refusedUnmarked($nested));

        expect(ini_get('zend.exception_ignore_args'))->toBe('0')
            ->and(refusedTraceHolds($unmarked, $outer))->toBe(['refusedUnmarked'])
            ->and(refusedTraceHolds(refusedThrown(fn () => refusedUnmarked([(object) ['client' => $nested]])), $outer))->toBe(['refusedUnmarked'])
            ->and(refusedTraceHolds(new RuntimeException('later', 0, $unmarked), $outer))->toBe(['refusedUnmarked'])
            ->and(refusedTraceHolds(refusedThrown(fn () => refusedMarked($nested)), $outer))->toBe([]);
    });
});
