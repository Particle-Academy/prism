<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismInvalidStreamDeadlineException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\Support\RequestTools;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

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
    foreach ([...array_keys(REFUSED_WAYS), 'openai', 'anthropic'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.azure.url', config('refused.azure_url', 'https://example.openai.azure.com/openai/deployments/m'));
    config()->set('prism.providers.azure.deployment_name', 'm');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');

    $ran = new ArrayObject;
    $bodies = new ArrayObject;
    Http::fake(function ($request) use ($bodies, $provider, $way) {
        $bodies[] = $request->body();

        return Http::response(refusedReply($provider, $way === 'stream'), 200, ['Content-Type' => $way === 'stream' ? 'text/event-stream' : 'application/json']);
    });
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
        $request = $request->using($provider, 'm')->withTools([$pay, ...$others])->withMaxSteps(3)->withMessages($messages);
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

it('does not refuse a structured request for a choice that is not sent with it', function (string $provider): void {
    $request = Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))
        ->using(strtolower($provider), 'm')->withToolChoice(ToolChoice::None)->withMessages([new UserMessage('go')])->toRequest();

    ReplayPreflight::check("Prism\\Prism\\Providers\\{$provider}\\Handlers\\Structured", $request);

    expect(RequestTools::build($provider, $request))->toBe([]);
})->with(array_values(array_diff(ReplayPreflight::MESSAGES_ONLY, RequestTools::SENT_WITH_A_SCHEMA)));

it('runs no approved tool beside a strict tool with an optional parameter where every one must be required', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q', required: false)->withProviderOptions(['strict' => true])->using(fn (): string => 'found');
    $seen = refusedPlay($provider, $way, [fn () => null, fn () => null, fn () => $find->withProviderOptions(['strict' => false])], [$find]);

    refusedIsRefused($seen[0], PrismException::class, REFUSED_STRICT);
    refusedIsRefused($seen[1], PrismException::class, REFUSED_STRICT);
    refusedIsSent($seen[2], $provider, $way);
})->with(fn (): iterable => refusedWays(['azure', 'deepseek']));

it('runs an approved tool once beside a strict tool that the provider takes', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withStringParameter('q', 'q', required: in_array($provider, ['azure', 'deepseek'], true))->withProviderOptions(['strict' => true])->using(fn (): string => 'found');

    refusedIsSent(refusedPlay($provider, $way, [fn () => null], [$find])[0], $provider, $way);
})->with(fn (): iterable => refusedWays());

it('runs no approved tool beside a parameter whose schema cannot be turned into the format of Gemini', function (string $provider, string $way): void {
    $find = Tool::as('find')->for('f')->withParameter(new RefusedOwnSchema)->using(fn (): string => 'found');
    $seen = refusedPlay($provider, $way, [fn () => null, fn () => null], [$find]);

    refusedIsRefused($seen[0], TypeError::class);
    refusedIsRefused($seen[1], TypeError::class);
})->with(fn (): iterable => refusedWays(['gemini', 'vertex']));

it('runs no approved tool for a response schema that Vertex cannot be sent, and runs it once on Gemini, which takes it as it is', function (): void {
    refusedIsRefused(refusedPlay('vertex', 'structured', [fn () => null], schema: new RefusedOwnSchema)[0], TypeError::class);
    refusedIsSent(refusedPlay('gemini', 'structured', [fn () => null], schema: new RefusedOwnSchema)[0], 'gemini', 'structured');
});

it('runs no approved tool for a stream whose deadline is no number of seconds', function (string $provider): void {
    $refused = fn ($request) => $request->withClientOptions(['stream_deadline' => -1]);
    $seen = refusedPlay($provider, 'stream', [$refused, $refused]);

    refusedIsRefused($seen[0], PrismInvalidStreamDeadlineException::class, 'The stream_deadline client option '.REFUSED_DEADLINE);
    refusedIsRefused($seen[1], PrismInvalidStreamDeadlineException::class, 'The stream_deadline client option '.REFUSED_DEADLINE);
})->with([...array_keys(REFUSED_WAYS), 'openai', 'anthropic']);

it('runs an approved tool once in a stream when the deadline can be used', function (string $provider): void {
    config()->set('prism.stream_deadline', 'soon');

    $seen = refusedPlay($provider, 'stream', [fn () => null, fn ($request) => $request->withClientOptions(['stream_deadline' => 60])]);

    refusedIsRefused($seen[0], PrismInvalidStreamDeadlineException::class, 'The prism.stream_deadline config value '.REFUSED_DEADLINE);
    refusedIsSent($seen[1], $provider, 'stream');
})->with(array_keys(REFUSED_WAYS));

it('reads no stream deadline for a request that is not streamed', function (string $provider, string $way): void {
    config()->set('prism.stream_deadline', 'soon');

    refusedIsSent(refusedPlay($provider, $way, [fn () => null])[0], $provider, $way);
})->with(fn (): iterable => array_filter(iterator_to_array(refusedWays()), fn (array $case): bool => $case[1] !== 'stream'));

it('runs no approved tool in a stream of Azure that allows no step', function (string $url): void {
    config()->set('refused.azure_url', $url);

    $refused = fn ($request) => $request->withMaxSteps(0);
    $seen = refusedPlay('azure', 'stream', [$refused, $refused]);

    refusedIsRefused($seen[0], PrismException::class, 'Maximum tool call chain depth exceeded');
    refusedIsRefused($seen[1], PrismException::class, 'Maximum tool call chain depth exceeded');
})->with(['https://example.openai.azure.com/openai/deployments/m', 'https://example.openai.azure.com/openai/v1']);
