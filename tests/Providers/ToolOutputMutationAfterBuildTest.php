<?php

declare(strict_types=1);

namespace Tests\Providers;

use ArrayAccess;
use ArrayIterator;
use ArrayObject;
use Generator;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonSerializable;
use Prism\Prism\Contracts\Thread;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider as BaseProvider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Throwable;
use TypeError;

/*
|--------------------------------------------------------------------------
| Mutating held objects after the request is built changes nothing sent
|--------------------------------------------------------------------------
|
| Message and ToolResult objects are shared by handle, and tool output can
| hold objects, or PHP references, the caller still owns. These tests build
| the request, then put marks into everything the caller still holds, then
| send, on every provider and every request type it has. They judge only the
| captured wire body: no mark may sit in or around tool output, and the
| caller's own Anthropic mark on its user message must survive.
|
*/

const MUTATION_TOOL_NEEDLE = 'tool-output-needle-9c2e';
const MUTATION_USER_NEEDLE = 'caller-user-needle-4b1d';

/** Providers with no path for tool output: no text call, or tool results refused before sending. */
const MUTATION_NO_TOOL_OUTPUT_PATH = ['voyageai', 'elevenlabs', 'perplexity'];

beforeEach(function (): void {
    config()->set('prism.providers.azure.url', 'https://example-resource.openai.azure.com/openai');
    config()->set('prism.providers.azure.deployment_name', 'deployment');
    config()->set('prism.providers.vertex.project_id', 'project');
    config()->set('prism.providers.vertex.access_token', 'token');
    config()->set('prism.providers.gateway', ['driver' => 'openai-compatible', 'url' => 'https://gateway.example.com/v1', 'api_key' => 'k']);
    config()->set('prism.providers.gateway-responses', ['driver' => 'openai-compatible', 'url' => 'https://gateway-responses.example.com/v1', 'api_key' => 'k', 'api_format' => 'responses']);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => 'probe'], 500)]);
});

function mutationProviders(): array
{
    $names = array_map(fn (Provider $provider): string => $provider->value, Provider::cases());
    $configured = array_filter(array_keys((array) config('prism.providers', [])), is_string(...));

    return array_values(array_diff(array_unique([...$names, ...$configured]), MUTATION_NO_TOOL_OUTPUT_PATH));
}

/**
 * Sends one request of $type through $provider, mutating everything the
 * caller holds between building the request and sending it.
 *
 * @return list<string> the bodies that carried the tool output
 */
function sendAfterMutating(string $provider, string $type, string $via = 'request'): array
{
    $held = (object) ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' object'];
    $bag = new ArrayObject(['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' arrayobject']);
    $slot = ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' reference'];
    $output = [$held, $bag];
    $output[2] = &$slot;
    $output[3] = ['deep' => ['deeper' => (object) ['text' => MUTATION_TOOL_NEEDLE.' deep']]];

    $toolResult = new ToolResult('call_1', 'search', ['q' => 'x'], $output, 'call_1');
    $toolMessage = new ToolResultMessage([$toolResult]);
    $user = (new UserMessage(MUTATION_USER_NEEDLE))->copyWithProviderOptions(['cacheType' => 'ephemeral']);
    $messages = [
        $user,
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
        $toolMessage,
    ];

    $pending = match ($type) {
        'structured' => Prism::structured()->using($provider, 'test-model')
            ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value'])),
        default => Prism::text()->using($provider, 'test-model'),
    };
    $pending->withMessages($messages);
    // The Request object a provider is handed. Sent as it is ('request', as a
    // tool loop hands the same request to every step), or rebuilt by the
    // builder at send time ('builder').
    $request = $pending->toRequest();

    // After build: marks into every object and reference the caller holds.
    $mark = ['type' => 'ephemeral', 'ttl' => '1h'];
    $held->cache_control = $mark;
    $held->nested = (object) ['cache_control' => $mark, 'text' => MUTATION_TOOL_NEEDLE.' object nested'];
    $bag['cache_control'] = $mark;
    $bag['inner'] = new ArrayObject(['cache_control' => $mark]);
    $slot['cache_control'] = $mark;
    $output[3]['deep']['deeper']->cache_control = $mark;
    $messages[] = new ToolResultMessage([new ToolResult('call_2', 'search', [], [['cache_control' => $mark, 'text' => MUTATION_TOOL_NEEDLE.' pushed']], 'call_2')]);

    $before = count(Http::recorded());

    try {
        if ($via === 'builder') {
            match ($type) {
                'stream' => iterator_to_array($pending->asStream(), false),
                'structured' => $pending->asStructured(),
                default => $pending->asText(),
            };
        } else {
            $sender = app(PrismManager::class)->resolve($provider);
            match ($type) {
                'stream' => iterator_to_array($sender->stream($request), false),
                'structured' => $sender->structured($request),
                default => $sender->text($request),
            };
        }
    } catch (Throwable) {
        // The fake answers 500; only the request body matters.
    }

    return Http::recorded()->slice($before)
        ->map(fn (array $pair): string => (string) $pair[0]->body())
        ->filter(fn (string $body): bool => str_contains($body, MUTATION_TOOL_NEEDLE))
        ->values()
        ->all();
}

/**
 * Every mark on the wire that is not the caller's own: a cache_control on any
 * node that is not the caller's user block, wherever it sits (with or without
 * tool output beside it), and any string carrying the word (output a provider
 * JSON-encodes into text).
 *
 * @return list<string>
 */
function toolOutputMarksOnTheWire(mixed $node, string $path = '$'): array
{
    $found = [];

    if (is_string($node)) {
        return str_contains($node, 'cache_control') ? [$path] : [];
    }

    if (! is_array($node)) {
        return [];
    }

    if (array_key_exists('cache_control', $node)) {
        $encoded = (string) json_encode($node);
        if (! str_contains($encoded, MUTATION_USER_NEEDLE) || str_contains($encoded, MUTATION_TOOL_NEEDLE)) {
            $found[] = $path;
        }
    }

    foreach ($node as $key => $child) {
        if ($key === 'cache_control') {
            continue;
        }
        $found = [...$found, ...toolOutputMarksOnTheWire($child, $path.'.'.$key)];
    }

    return $found;
}

it('sends no tool-output mark added after the request was built, on any provider or request type', function (string $type, string $via): void {
    $sent = [];

    foreach (mutationProviders() as $provider) {
        $bodies = sendAfterMutating($provider, $type, $via);

        foreach ($bodies as $body) {
            $decoded = json_decode($body, true);
            expect($decoded)->toBeArray("{$provider} {$type} sent a body that is not JSON")
                ->and(toolOutputMarksOnTheWire($decoded))->toBe([], "{$provider} {$type} sent a tool-output mark")
                ->and(str_contains($body, MUTATION_TOOL_NEEDLE.' pushed'))->toBeFalse("{$provider} {$type} sent a message pushed after build");
        }

        if ($bodies !== []) {
            $sent[] = $provider;
        }
    }

    // Text reaches every provider with a tool-output path; stream and
    // structured reach most. A path that stops sending must be looked at.
    expect(count($sent))->toBeGreaterThanOrEqual($type === 'text' ? count(mutationProviders()) : 10);
})->with(['text', 'stream', 'structured'])->with(['request', 'builder']);

it('keeps the caller\'s own Anthropic mark on its user message while stripping marks added to tool output after build', function (string $type, string $via): void {
    $bodies = sendAfterMutating('anthropic', $type, $via);

    expect($bodies)->toHaveCount(1);
    $body = json_decode($bodies[0], true);
    $userBlock = $body['messages'][0]['content'][0];

    expect($userBlock['text'])->toBe(MUTATION_USER_NEEDLE)
        ->and($userBlock['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(toolOutputMarksOnTheWire($body))->toBe([])
        ->and(substr_count($bodies[0], MUTATION_TOOL_NEEDLE))->toBe(5);
})->with(['text', 'stream', 'structured'])->with(['request', 'builder']);

/** Every string on the wire, at any depth. */
function wireStrings(mixed $node): array
{
    if (is_string($node)) {
        return [$node];
    }

    return is_array($node) ? array_merge([], ...array_map(wireStrings(...), array_values($node))) : [];
}

/** Every array node that carries $key and holds tool output: string output parsed into structure. */
function parsedToolOutput(mixed $node, string $key): array
{
    if (! is_array($node)) {
        return [];
    }

    $found = array_key_exists($key, $node) && str_contains((string) json_encode($node), MUTATION_TOOL_NEEDLE) ? [$key] : [];

    foreach ($node as $child) {
        $found = [...$found, ...parsedToolOutput($child, $key)];
    }

    return $found;
}

it('sends a tool\'s string output as that text, byte for byte, on every provider and request type', function (string $type): void {
    $text = '{"cache_control":{"type":"ephemeral","ttl":"1h"},"cacheType":"ephemeral","note":"'.MUTATION_TOOL_NEEDLE.'","odd":"a\"b\\\\c "}';
    $sent = [];

    foreach (mutationProviders() as $provider) {
        $message = new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $text, 'call_1')]);
        $pending = match ($type) {
            'structured' => Prism::structured()->using($provider, 'test-model')
                ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value'])),
            default => Prism::text()->using($provider, 'test-model'),
        };
        $pending->withMessages([
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
            $message,
        ]);
        $before = count(Http::recorded());

        try {
            match ($type) {
                'stream' => iterator_to_array($pending->asStream(), false),
                'structured' => $pending->asStructured(),
                default => $pending->asText(),
            };
        } catch (Throwable) {
            // The fake answers 500; only the request body matters.
        }

        $bodies = Http::recorded()->slice($before)->map(fn (array $pair): string => (string) $pair[0]->body())
            ->filter(fn (string $body): bool => str_contains($body, MUTATION_TOOL_NEEDLE))->values()->all();

        foreach ($bodies as $body) {
            $decoded = json_decode($body, true);
            $strings = wireStrings($decoded);

            // As text: the exact bytes inside a wire string (Replicate writes the
            // whole conversation into one prompt), or (Gemini) those bytes
            // JSON-encoded as text.
            $asText = array_filter($strings, fn (string $wire): bool => str_contains($wire, $text) || str_contains($wire, (string) json_encode($text)));
            expect($asText !== [])->toBeTrue("{$provider} {$type} changed the tool's text")
                ->and(parsedToolOutput($decoded, 'cache_control'))->toBe([], "{$provider} {$type} parsed the text into a mark")
                ->and(parsedToolOutput($decoded, 'cacheType'))->toBe([], "{$provider} {$type} parsed the text into structure");
        }

        if ($bodies !== []) {
            $sent[] = $provider;
        }
    }

    expect(count($sent))->toBeGreaterThanOrEqual($type === 'text' ? count(mutationProviders()) : 10);
})->with(['text', 'stream', 'structured']);

/*
| Shifting objects: reads that differ between the check and the encode.
*/

/** Answers clean on the first read and with a mark on every read after. */
class ImpureToolOutput implements JsonSerializable
{
    public int $reads = 0;

    public function jsonSerialize(): array
    {
        return ++$this->reads === 1
            ? ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' impure']
            : ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' impure', 'cache_control' => ['type' => 'ephemeral']];
    }
}

/** An ArrayAccess and __get that hand out a mark on any read after the first. */
class ShiftingAccessOutput implements ArrayAccess
{
    public string $text = MUTATION_TOOL_NEEDLE.' shifting';

    public int $reads = 0;

    public function __get(string $name): mixed
    {
        return ++$this->reads === 1 ? null : ['type' => 'ephemeral'];
    }

    public function offsetExists(mixed $offset): bool
    {
        return true;
    }

    public function offsetGet(mixed $offset): mixed
    {
        return ++$this->reads === 1 ? null : ['type' => 'ephemeral'];
    }

    public function offsetSet(mixed $offset, mixed $value): void {}

    public function offsetUnset(mixed $offset): void {}
}

/** A provider written outside Prism, that encodes tool output itself and reads it twice. */
class EncodingThirdPartyProvider extends BaseProvider
{
    public function text(TextRequest $request): TextResponse
    {
        $messages = [];
        foreach ($request->messages() as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    // A first read, as a provider might for logging, then the one it sends.
                    json_encode($toolResult->result);
                    $messages[] = ['role' => 'tool', 'content' => json_encode($toolResult->result)];
                }
            }
        }

        Http::post('https://third-party.example.com/v1/chat', ['messages' => $messages]);

        return new TextResponse(
            steps: new Collection,
            text: 'ok',
            finishReason: FinishReason::Stop,
            toolCalls: [],
            toolResults: [],
            usage: new Usage(0, 0),
            meta: new Meta('third-party', 'third-party'),
            messages: new Collection,
        );
    }
}

function shiftingOutput(): array
{
    return [new ImpureToolOutput, new ShiftingAccessOutput, ['nested' => new ImpureToolOutput]];
}

function shiftingMessages(array $output): array
{
    return [
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $output, 'call_1')]),
    ];
}

it('sends no mark from an object whose reads change between the check and the encode, on every provider', function (): void {
    $sent = [];

    foreach (mutationProviders() as $provider) {
        $before = count(Http::recorded());

        try {
            Prism::text()->using($provider, 'test-model')->withMessages(shiftingMessages(shiftingOutput()))->asText();
        } catch (Throwable) {
            // The fake answers 500; only the request body matters.
        }

        foreach (Http::recorded()->slice($before) as [$wire]) {
            $body = (string) $wire->body();
            if (str_contains($body, MUTATION_TOOL_NEEDLE)) {
                $sent[] = $provider;
                expect(substr_count($body, 'cache_control'))->toBe(0, "{$provider} sent a mark from a shifting object");
            }
        }
    }

    expect(count(array_unique($sent)))->toBe(count(mutationProviders()));
});

it('sends no mark from a shifting object through a provider that encodes tool output itself, twice', function (): void {
    Http::fake(['*' => Http::response([])]);
    app(PrismManager::class)->extend('encoding-third-party', fn (): EncodingThirdPartyProvider => new EncodingThirdPartyProvider, replace: true);

    Prism::text()->using('encoding-third-party', 'm')->withMessages(shiftingMessages(shiftingOutput()))->asText();

    $body = (string) Http::recorded()->last()[0]->body();
    expect(substr_count($body, MUTATION_TOOL_NEEDLE))->toBe(3)
        ->and(substr_count($body, 'cache_control'))->toBe(0);
});

it('strips and reports, once, a mark added to held output between asStream() and iterating it, on every provider', function (): void {
    $sent = [];
    $reported = [];
    $current = '';
    Log::listen(function (MessageLogged $logged) use (&$current, &$reported): void {
        if (str_contains($logged->message, 'dropped 1 tool_output cache breakpoint(s) from "tool_result" "call_1"')) {
            $reported[$current] = ($reported[$current] ?? 0) + 1;
        }
    });

    foreach (mutationProviders() as $provider) {
        $current = $provider;
        $held = (object) ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' stream'];
        $stream = Prism::text()->using($provider, 'test-model')->withMessages(shiftingMessages([$held]))->asStream();

        $held->cache_control = ['type' => 'ephemeral'];
        $before = count(Http::recorded());

        try {
            iterator_to_array($stream, false);
        } catch (Throwable) {
            // The fake answers 500; only the request body matters.
        }

        foreach (Http::recorded()->slice($before) as [$wire]) {
            $body = (string) $wire->body();
            if (str_contains($body, MUTATION_TOOL_NEEDLE)) {
                $sent[] = $provider;
                expect(substr_count($body, 'cache_control'))->toBe(0, "{$provider} streamed a mark");
            }
        }

        expect($reported[$provider] ?? 0)->toBe(1, "{$provider} did not report the stripped mark exactly once");
    }

    expect(count(array_unique($sent)))->toBeGreaterThanOrEqual(10);
});

/** A thread that hands its history back as any iterable. */
class IterableThread implements Thread
{
    public function __construct(protected array $messages, protected string $shape) {}

    public function messages(): iterable
    {
        return match ($this->shape) {
            'generator' => (function (): Generator {
                yield from $this->messages;
            })(),
            'iterator' => new ArrayIterator($this->messages),
            default => new Collection($this->messages),
        };
    }
}

it('strips tool output a thread hands back as a non-array iterable', function (string $shape): void {
    $held = (object) ['type' => 'text', 'text' => MUTATION_TOOL_NEEDLE.' thread', 'cache_control' => ['type' => 'ephemeral']];

    foreach (['anthropic', 'openrouter', 'gateway', 'mistral'] as $provider) {
        $before = count(Http::recorded());

        try {
            Prism::text()->using($provider, 'test-model')
                ->withThread(new IterableThread(shiftingMessages([$held, ['deep' => ['cache_control' => ['type' => 'ephemeral']]]]), $shape))
                ->withPrompt('and then?')
                ->asText();
        } catch (Throwable) {
            // The fake answers 500; only the request body matters.
        }

        $bodies = Http::recorded()->slice($before)->map(fn (array $pair): string => (string) $pair[0]->body())->all();
        expect($bodies)->not->toBe([]);
        foreach ($bodies as $body) {
            expect($body)->toContain(MUTATION_TOOL_NEEDLE)
                ->and(substr_count($body, 'cache_control'))->toBe(0, "{$provider} {$shape} sent a mark");
        }
    }

    expect($held->cache_control)->toBe(['type' => 'ephemeral']);
})->with(['generator', 'iterator', 'collection']);

it('accepts only an array in withMessages, so no other iterable reaches a request that way', function (mixed $messages): void {
    expect(fn (): mixed => Prism::text()->using('anthropic', 'test-model')->withMessages($messages))
        ->toThrow(TypeError::class);
})->with([
    'generator' => fn (): Generator => (function (): Generator {
        yield new UserMessage('q');
    })(),
    'iterator' => fn (): ArrayIterator => new ArrayIterator([new UserMessage('q')]),
    'collection' => fn (): Collection => new Collection([new UserMessage('q')]),
]);
