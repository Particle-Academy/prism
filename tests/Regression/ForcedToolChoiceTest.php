<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Providers\Qwen\Handlers\Text as QwenText;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * A forced tool choice makes the model call a tool once in a turn. A run that
 * waited and goes on is the same turn, so the choice is not applied again.
 * Every row compares the request with the one that asks for no tool.
 */

/**
 * The first request of a run. `pay` asks for approval, `show` belongs to the
 * client and `look` just runs.
 *
 * @param  list<object>  $messages
 */
function forcedChoiceBody(string $provider, string $mode, array $messages, string|ToolChoice $choice): string
{
    foreach (['openai', 'anthropic', 'gemini', 'deepseek', 'groq', 'mistral', 'openrouter', 'requesty', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    config()->set('prism.providers.openai.api_format', $provider === 'openai chat' ? 'chat_completions' : 'responses');
    config()->set('prism.providers.azure.url', 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    config()->set('prism.providers.vertex', [...config('prism.providers.vertex', []), 'project_id' => 'p', 'region' => 'us-central1', 'access_token' => 't', 'credentials_path' => null]);
    $bodies = [];
    // Fakes add up, so each send starts with its own.
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response(['error' => ['message' => 'enough']], 400);
    });
    $tool = fn (string $name) => Tool::as($name)->for('t')->withStringParameter('to', 't');
    $run = fn (string $to): string => "DONE_{$to}";
    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using($provider === 'openai chat' ? 'openai' : $provider, 'm')
        ->withTools([$tool('pay')->using($run)->requiresApproval(), $tool('show')->clientExecuted(), $tool('look')->using($run)])
        ->withToolChoice($choice)->withMessages($messages);

    try {
        match ($mode) {
            'text' => $pending->asText(),
            'structured' => $pending->asStructured(),
            'stream' => iterator_to_array($pending->asStream(), false),
        };
    } catch (Throwable $e) {
        // The answer is an error, and only the request is read.
        if ($bodies === []) {
            throw $e;
        }
    }

    return $bodies[0];
}

function forcedChoiceStep(string $tool, bool $asked = true): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall("item_{$tool}", $tool, ['to' => 'Bob'], "call_{$tool}")], [], $asked && $tool === 'pay' ? [new ToolApprovalRequest('apr_1', 'item_pay')] : []);
}

function forcedChoiceResult(string $tool): ToolResult
{
    return new ToolResult("item_{$tool}", $tool, ['to' => 'Bob'], 'DONE_Bob', "call_{$tool}");
}

function forcedChoiceAnswer(bool $approved): ToolResultMessage
{
    return new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_1', $approved)]);
}

dataset('requests with a tool choice', function (): Generator {
    foreach (['openai', 'openai chat', 'anthropic', 'azure', 'deepseek', 'gemini', 'groq', 'mistral', 'openrouter', 'requesty', 'vertex', 'xai', 'z'] as $provider) {
        foreach (['text', 'stream', ...(in_array($provider, ['openai', 'anthropic', 'gemini', 'mistral', 'openrouter', 'requesty', 'vertex'], true) ? ['structured'] : [])] as $mode) {
            yield "{$provider}, {$mode}" => [$provider, $mode];
        }
    }
});

it('does not force a tool again when a run that waited goes on', function (string $provider, string $mode): void {
    $approved = [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(true)];
    $shown = [new UserMessage('go'), forcedChoiceStep('show'), new ToolResultMessage([forcedChoiceResult('show')])];

    foreach ([[$approved, 'pay'], [$shown, 'show']] as [$messages, $name]) {
        $free = forcedChoiceBody($provider, $mode, $messages, ToolChoice::Auto);

        // These take the name of a tool, and no choice of any tool.
        foreach (in_array($provider, ['deepseek', 'openrouter', 'requesty'], true) ? [$name] : [$name, ToolChoice::Any] as $choice) {
            expect($free)->toContain('DONE_Bob')
                ->and(forcedChoiceBody($provider, $mode, $messages, $choice))->toBe($free);
        }
    }
})->with('requests with a tool choice');

dataset('turns that already called the tool', [
    'the call was denied' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(false)]],
    'the call has no decision' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay')]],
    'the step was stored without its question' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay', asked: false)]],
    'the result is stored, and the request is sent again' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(true), new ToolResultMessage([forcedChoiceResult('pay')])]],
    'a later step of the turn waited' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay'), new ToolResultMessage([forcedChoiceResult('pay')]), forcedChoiceStep('show'), new ToolResultMessage([forcedChoiceResult('show')])]],
]);

it('does not force a tool again once the turn called it', function (array $messages, string $provider, string $mode): void {
    $free = forcedChoiceBody($provider, $mode, $messages, ToolChoice::Auto);

    expect(forcedChoiceBody($provider, $mode, $messages, 'pay'))->toBe($free)
        ->and(forcedChoiceBody($provider, $mode, $messages, ToolChoice::Any))->toBe($free);
})->with('turns that already called the tool')->with(['openai', 'anthropic'])->with(['text', 'stream', 'structured']);

dataset('turns that did not call the tool', [
    'the first request' => [fn (): array => [new UserMessage('go')], ['pay', ToolChoice::Any]],
    'a new message after the step' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(true), new UserMessage('again')], ['pay', ToolChoice::Any]],
    'a finished turn, then a new message' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('show'), new ToolResultMessage([forcedChoiceResult('show')]), new AssistantMessage('done'), new UserMessage('again')], ['show', ToolChoice::Any]],
    'another tool than the one that waited' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(true)], ['look']],
    'a call of the tool in an earlier turn' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('look'), new ToolResultMessage([forcedChoiceResult('look')]), new UserMessage('pay'), forcedChoiceStep('pay'), forcedChoiceAnswer(true)], ['look']],
    'a step that did not wait' => [fn (): array => [new UserMessage('go'), forcedChoiceStep('look'), new ToolResultMessage([forcedChoiceResult('look')])], ['look', ToolChoice::Any]],
]);

it('forces the tool as asked', function (array $messages, array $choices, string $provider, string $mode): void {
    $free = forcedChoiceBody($provider, $mode, $messages, ToolChoice::Auto);

    foreach ($choices as $choice) {
        $forced = json_decode(forcedChoiceBody($provider, $mode, $messages, $choice), true);

        expect($forced['tool_choice'])->not->toBe(json_decode($free, true)['tool_choice'] ?? null)
            ->and(json_encode($forced['tool_choice']))->toContain(is_string($choice) ? $choice : ($provider === 'openai' ? 'required' : 'any'));
    }
})->with('turns that did not call the tool')->with(['openai', 'anthropic'])->with(['text', 'stream', 'structured']);

it('keeps the choice of no tool when a run that waited goes on', function (): void {
    $body = json_decode(forcedChoiceBody('openai', 'text', [new UserMessage('go'), forcedChoiceStep('pay'), forcedChoiceAnswer(true)], ToolChoice::None), true);

    expect($body['tool_choice'])->toBe('none');
});

it('still refuses a choice the provider does not take, also in a handler that extends one', function (): void {
    $handler = (new class(Http::baseUrl('https://qwen.example.test')) extends QwenText {})::class;
    $request = Prism::text()->using('qwen', 'm')->withTools([Tool::as('pay')->for('t')->using(fn (): string => 'x')])->withPrompt('go')->withToolChoice(ToolChoice::Any)->toRequest();

    expect(fn () => ReplayPreflight::buildTools($handler, $request))->toThrow(InvalidArgumentException::class);
});

/** An `https` transport in this process, for the Azure v1 stream. It opens no connection and refuses any other address. */
class ForcedChoiceTransport
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    public static array $replies = [];

    /** @var list<string> */
    public static array $bodies = [];

    private string $reply = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        self::$bodies[] = stream_context_get_options($this->context)['http']['content'];
        $this->reply = array_shift(self::$replies) ?? '';

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr($this->reply, $this->position, $count);
        $this->position += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->reply);
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

/**
 * The requests of a run whose first reply calls `look` and whose second answers.
 *
 * @return list<array<string, mixed>>
 */
function forcedChoiceRun(string $provider, string $mode, string|ToolChoice $choice): array
{
    foreach (['openai', 'deepseek', 'groq', 'mistral', 'openrouter', 'requesty', 'xai', 'z', 'azure'] as $name) {
        config()->set("prism.providers.{$name}.api_key", 'k');
    }

    $native = $provider === 'azure v1';
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.azure.url', $native ? 'https://offline.invalid/openai/v1' : 'https://test-resource.openai.azure.com');
    config()->set('prism.providers.azure.api_version', $native ? 'v1' : '2024-10-21');
    config()->set('prism.providers.z.url', 'https://z.example.test');
    $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{"to":"Bob"}']];
    $message = [['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => 0, ...$call]]], ['role' => 'assistant', 'content' => '{"a":"b"}']];
    $replies = array_map(function (int $step) use ($message, $mode): string {
        $reply = fn (array $choice): string => json_encode(['id' => 'c', 'model' => 'm', 'created' => 1, 'choices' => [['index' => 0, ...$choice]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
        $end = $step === 0 ? 'tool_calls' : 'stop';

        return $mode === 'stream'
            ? 'data: '.$reply(['delta' => $message[$step], 'finish_reason' => null])."\n\ndata: ".$reply(['delta' => (object) [], 'finish_reason' => $end])."\n\ndata: [DONE]\n\n"
            : $reply(['message' => $message[$step], 'finish_reason' => $end]);
    }, [0, 1]);

    $pending = ($mode === 'structured' ? Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])) : Prism::text())
        ->using(['openai chat' => 'openai', 'azure v1' => 'azure'][$provider] ?? $provider, 'm')
        ->withTools([Tool::as('look')->for('t')->withStringParameter('to', 't')->using(fn (string $to): string => "DONE_{$to}")])
        ->withToolChoice($choice)->withMaxSteps(2)->withPrompt('go');

    Http::swap(new Factory);
    $bodies = [];
    Http::fake(function ($request) use (&$bodies, &$replies, $mode) {
        $bodies[] = $request->body();

        return Http::response(count($replies) > 1 ? array_shift($replies) : $replies[0], 200, ['Content-Type' => $mode === 'stream' ? 'text/event-stream' : 'application/json']);
    });

    if ($native) {
        ForcedChoiceTransport::$replies = $replies;
        ForcedChoiceTransport::$bodies = [];
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', ForcedChoiceTransport::class);
    }

    try {
        match ($mode) {
            'text' => $pending->asText(),
            'structured' => $pending->asStructured(),
            'stream' => iterator_to_array($pending->asStream(), false),
        };
    } finally {
        if ($native) {
            stream_wrapper_restore('https');
        }
    }

    return array_map(fn (string $body): array => json_decode($body, true), $native ? ForcedChoiceTransport::$bodies : $bodies);
}

dataset('runs with a tool choice', function (): Generator {
    foreach (['openai chat', 'azure', 'deepseek', 'groq', 'mistral', 'openrouter', 'requesty', 'xai', 'z'] as $provider) {
        foreach (['text', 'stream', ...(in_array($provider, ['mistral', 'openrouter', 'requesty'], true) ? ['structured'] : [])] as $mode) {
            yield "{$provider}, {$mode}" => [$provider, $mode];
        }
    }

    yield 'azure v1, stream' => ['azure v1', 'stream'];
});

it('does not force a tool again in the next step of a run', function (string $provider, string $mode): void {
    $free = forcedChoiceRun($provider, $mode, ToolChoice::Auto);

    // These take the name of a tool, and no choice of any tool.
    foreach (in_array($provider, ['deepseek', 'openrouter', 'requesty'], true) ? ['look'] : ['look', ToolChoice::Any] as $choice) {
        $forced = forcedChoiceRun($provider, $mode, $choice);

        expect(count($forced))->toBeGreaterThan(1)
            ->and(json_encode($forced[1]))->toContain('DONE_Bob')
            ->and($forced[0]['tool_choice'])->not->toBe($free[0]['tool_choice'] ?? null)
            ->and(array_slice($forced, 1))->toBe(array_slice($free, 1));
    }
})->with('runs with a tool choice');
