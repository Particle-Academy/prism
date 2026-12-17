<?php

declare(strict_types=1);

namespace Tests\Providers;

use ArrayObject;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/*
|--------------------------------------------------------------------------
| No in-place bypass: mutating held objects after the request is built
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
 * Every place a mark sits in or around tool output: a node with a
 * cache_control key whose subtree holds tool output, or a string (output a
 * provider JSON-encodes into text) holding both.
 *
 * @return list<string>
 */
function toolOutputMarksOnTheWire(mixed $node, string $path = '$'): array
{
    $found = [];

    if (is_string($node)) {
        return str_contains($node, MUTATION_TOOL_NEEDLE) && str_contains($node, 'cache_control') ? [$path] : [];
    }

    if (! is_array($node)) {
        return [];
    }

    if (array_key_exists('cache_control', $node) && str_contains((string) json_encode($node), MUTATION_TOOL_NEEDLE)) {
        $found[] = $path;
    }

    foreach ($node as $key => $child) {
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
