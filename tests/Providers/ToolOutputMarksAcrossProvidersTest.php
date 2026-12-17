<?php

declare(strict_types=1);

namespace Tests\Providers;

use ArrayObject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider as BaseProvider;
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

/*
|--------------------------------------------------------------------------
| Tool output is data, on every provider
|--------------------------------------------------------------------------
|
| A gateway (OpenRouter, Requesty, any OpenAI-compatible URL in front of a
| Claude model) honours cache_control on content parts even in OpenAI-shaped
| messages, so a mark inside tool output is a breakpoint the tool's author
| placed. Every provider sends tool output through ToolResult::wireResult().
| These tests enter where a caller enters, Prism::text(), and judge only the
| request body that reaches the wire.
|
*/

const ACROSS_NEEDLE = 'tool-output-needle-7f3a';

/** Tool output carrying $marks nested marks, at several depths. */
function markedOutput(int $marks): array
{
    $blocks = [];
    for ($i = 0; $i < $marks; $i++) {
        $blocks[] = [
            'type' => 'text',
            'text' => ACROSS_NEEDLE." {$i}",
            'cache_control' => ['type' => 'ephemeral'],
            'meta' => ['deeper' => ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]],
        ];
    }

    return $blocks;
}

function sendToolOutputThrough(string $provider, mixed $output, array $toolResultOptions = []): void
{
    $message = new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $output, 'call_1')]);
    foreach ($toolResultOptions as $key => $value) {
        $message = $message->withProviderOptions([$key => $value]);
    }

    try {
        Prism::text()->using($provider, 'test-model')->withMessages([
            new UserMessage('q'),
            new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
            $message,
        ])->asText();
    } catch (Throwable) {
        // The fake answers 500; only the request body matters here.
    }
}

beforeEach(function (): void {
    config()->set('prism.providers.azure.url', 'https://example-resource.openai.azure.com/openai');
    config()->set('prism.providers.azure.deployment_name', 'deployment');
    config()->set('prism.providers.vertex.project_id', 'project');
    config()->set('prism.providers.vertex.access_token', 'token');
    config()->set('prism.providers.gateway', ['driver' => 'openai-compatible', 'url' => 'https://gateway.example.com/v1', 'api_key' => 'k']);
    config()->set('prism.providers.gateway-responses', ['driver' => 'openai-compatible', 'url' => 'https://gateway-responses.example.com/v1', 'api_key' => 'k', 'api_format' => 'responses']);
    Http::preventStrayRequests();
});

/** Every provider a caller can name: the built-ins and every configured entry. */
function everyRegisteredProvider(): array
{
    $names = array_map(fn (Provider $provider): string => $provider->value, Provider::cases());
    $configured = array_keys((array) config('prism.providers', []));

    return array_values(array_unique([...$names, ...array_filter($configured, is_string(...))]));
}

/** Providers with no path for tool output: no text call, or tool results refused before sending. */
const NO_TOOL_OUTPUT_PATH = ['voyageai', 'elevenlabs', 'perplexity'];

it('sends no cache_control from tool output on any registered provider', function (): void {
    Log::spy();
    Http::fake(['*' => Http::response(['error' => 'probe'], 500)]);
    $silent = [];

    foreach (everyRegisteredProvider() as $provider) {
        $before = count(Http::recorded());
        sendToolOutputThrough($provider, markedOutput(5));
        $bodies = Http::recorded()->slice($before)
            ->map(fn (array $pair): string => (string) $pair[0]->body())
            ->filter(fn (string $body): bool => str_contains($body, ACROSS_NEEDLE))
            ->all();

        if ($bodies === []) {
            $silent[] = $provider;

            continue;
        }

        foreach ($bodies as $body) {
            expect(substr_count($body, 'cache_control'))->toBe(0, "{$provider} sent a mark from tool output");
        }
    }

    // A provider that newly sends nothing must be looked at, not skipped.
    expect($silent)->toBe(NO_TOOL_OUTPUT_PATH)
        ->and(count(everyRegisteredProvider()))->toBeGreaterThan(count(NO_TOOL_OUTPUT_PATH) + 15);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, '10 tool_output cache breakpoint(s) from "tool_result" "call_1"'));
});

function fakeGatewayOk(): void
{
    Http::fake(['*' => Http::response([
        'id' => 'gen_1',
        'model' => 'anthropic/claude-sonnet-5-5',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
    ])]);
}

function gatewayBody(): array
{
    return json_decode((string) Http::recorded()[0][0]->body(), true);
}

function sendToGateway(string $provider, mixed $output, array $toolResultOptions = [], array $userMarks = []): void
{
    $message = new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], $output, 'call_1')]);
    if ($toolResultOptions !== []) {
        $message = $message->withProviderOptions($toolResultOptions);
    }

    Prism::text()->using($provider, 'anthropic/claude-sonnet-5-5')->withMessages([
        ...$userMarks,
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
        $message,
    ])->asText();
}

it('never refuses tool output carrying many marks, and sends none of them, through a gateway', function (string $provider): void {
    fakeGatewayOk();

    sendToGateway($provider, markedOutput(6), userMarks: [new UserMessage('q')]);

    $body = (string) Http::recorded()[0][0]->body();
    expect(substr_count($body, 'cache_control'))->toBe(0)
        ->and(substr_count($body, ACROSS_NEEDLE))->toBe(6);
})->with(['openrouter', 'requesty']);

it('keeps the caller\'s own marks through a gateway, and strips only the tool\'s', function (string $provider): void {
    fakeGatewayOk();

    sendToGateway(
        $provider,
        markedOutput(6),
        ['cacheType' => 'ephemeral'],
        [(new UserMessage('q'))->withProviderOptions(['cacheType' => 'ephemeral'])],
    );

    $body = gatewayBody();
    $toolMessage = collect($body['messages'])->firstWhere('role', 'tool');
    $toolPart = $toolMessage['content'][0];

    // The caller's two marks: one on the user message, one on the tool result block.
    expect(substr_count((string) json_encode($body), 'cache_control'))->toBe(2)
        ->and($toolPart['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(substr_count((string) json_encode($toolPart['content']), 'cache_control'))->toBe(0)
        ->and(substr_count((string) json_encode($toolPart['content']), ACROSS_NEEDLE))->toBe(6);
})->with(['openrouter', 'requesty']);

it('strips a tool\'s mark through a gateway without a caller mark, the legacy tool message shape', function (string $provider): void {
    fakeGatewayOk();

    sendToGateway($provider, markedOutput(1), userMarks: [new UserMessage('q')]);

    $toolMessage = collect(gatewayBody()['messages'])->firstWhere('role', 'tool');
    expect($toolMessage['tool_call_id'])->toBe('call_1')
        ->and($toolMessage['content'][0])->toBe(['type' => 'text', 'text' => ACROSS_NEEDLE.' 0', 'meta' => ['deeper' => []]]);
})->with(['openrouter', 'requesty']);

it('sends a local tool\'s string output as it is, through a gateway', function (string $provider): void {
    fakeGatewayOk();
    $text = '{"cache_control":{"type":"ephemeral"},"note":"'.ACROSS_NEEDLE.'"}';

    sendToGateway($provider, $text, userMarks: [new UserMessage('q')]);

    $toolMessage = collect(gatewayBody()['messages'])->firstWhere('role', 'tool');
    expect($toolMessage['content'])->toBe($text);
})->with(['openrouter', 'requesty']);

it('reads tool output only through wireResult in every provider map', function (): void {
    $offenders = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src/Providers'));

    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && preg_match('/->result\b(?!\s*\()/', (string) file_get_contents($file->getPathname())) === 1) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});

/** A provider written outside Prism: it maps tool output itself, from $request->messages(). */
class ThirdPartyToolOutputProvider extends BaseProvider
{
    public function text(TextRequest $request): TextResponse
    {
        $messages = [];
        foreach ($request->messages() as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $toolResult->toolCallId, 'content' => $toolResult->result];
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

it('strips tool output for a registered provider that maps tool results itself', function (): void {
    Http::fake(['*' => Http::response([])]);
    app(PrismManager::class)->extend('third-party-tool-output', fn (): ThirdPartyToolOutputProvider => new ThirdPartyToolOutputProvider, replace: true);

    sendToolOutputThrough('third-party-tool-output', markedOutput(5));

    $body = (string) Http::recorded()[0][0]->body();
    expect(substr_count($body, ACROSS_NEEDLE))->toBe(5)
        ->and(substr_count($body, 'cache_control'))->toBe(0);
});

it('reads tool output when the request is sent, so a mark added after withMessages never reaches the wire', function (): void {
    fakeGatewayOk();
    $held = (object) ['type' => 'text', 'text' => ACROSS_NEEDLE];
    $messages = [
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], [$held], 'call_1')]),
    ];
    $pending = Prism::text()->using('openrouter', 'anthropic/claude-sonnet-5-5')->withMessages($messages);

    $held->cache_control = ['type' => 'ephemeral'];
    $messages[] = new ToolResultMessage([new ToolResult('call_2', 'search', [], [['cache_control' => ['type' => 'ephemeral']]], 'call_2')]);
    $pending->asText();

    $body = (string) Http::recorded()[0][0]->body();
    expect(substr_count($body, ACROSS_NEEDLE))->toBe(1)
        ->and(substr_count($body, 'cache_control'))->toBe(0)
        ->and($held->cache_control)->toBe(['type' => 'ephemeral']);
});

it('reports a tool result\'s marks once, however often the conversation is read, and leaves the caller\'s result as it was', function (): void {
    fakeGatewayOk();
    Log::spy();
    $output = markedOutput(2);
    $toolResult = new ToolResult('call_1', 'search', ['q' => 'x'], $output, 'call_1');
    $request = new TextRequest(model: 'm', messages: [new ToolResultMessage([$toolResult])]);

    $request->messages();
    $request->messages();
    sendToGateway('openrouter', $output, userMarks: [new UserMessage('q')]);

    Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message): bool => str_contains($message, '4 tool_output cache breakpoint(s) from "tool_result" "call_1"'));
    expect($toolResult->result)->toBe($output)
        ->and($request->messages()[0]->toolResults[0]->result[0])->not->toHaveKey('cache_control');
});

/** A chain $depth deep where every level holds the next one twice, objects and ArrayObjects in turn. */
function sharedToolOutputDag(int $depth): object
{
    $node = (object) ['leaf' => true, 'cache_control' => ['type' => 'ephemeral']];

    for ($level = 0; $level < $depth; $level++) {
        $node = $level % 2 === 1 ? new ArrayObject(['a' => $node, 'b' => $node]) : (object) ['a' => $node, 'b' => $node];
    }

    return $node;
}

function sendSharedDag(string $provider, string $mode, int $depth): ?Throwable
{
    $pending = Prism::text()->using($provider, 'test-model')->withMessages([
        new UserMessage('q'),
        new AssistantMessage('', [new ToolCall('call_1', 'search', ['q' => 'x'], 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'search', ['q' => 'x'], ['root' => sharedToolOutputDag($depth)], 'call_1')]),
    ]);

    try {
        if ($mode === 'stream') {
            foreach ($pending->asStream() as $ignored) {
                // Drain.
            }
        } else {
            $pending->asText();
        }
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

it('refuses a shared-object DAG 30 levels deep before sending, in bounded time', function (string $provider, string $mode): void {
    Http::fake(['*' => Http::response(['error' => 'probe'], 500)]);
    $start = microtime(true);

    $error = sendSharedDag($provider, $mode, 30);

    expect($error)->toBeInstanceOf(PrismException::class)
        ->and($error->errorCode())->toBe('invalid_tool_output')
        ->and(microtime(true) - $start)->toBeLessThan(5.0);
    Http::assertNothingSent();
})->with(['anthropic', 'openai', 'gemini', 'mistral', 'openrouter'])->with(['text', 'stream']);

it('sends a small shared-object DAG whole, with no mark, on the providers', function (string $provider, string $mode): void {
    Http::fake(['*' => Http::response(['error' => 'probe'], 500)]);

    sendSharedDag($provider, $mode, 8);

    $body = (string) Http::recorded()->first()[0]->body();
    expect(substr_count($body, 'leaf'))->toBe(256)
        ->and(substr_count($body, 'cache_control'))->toBe(0);
})->with(['anthropic', 'openai', 'gemini', 'mistral', 'openrouter'])->with(['text', 'stream']);
