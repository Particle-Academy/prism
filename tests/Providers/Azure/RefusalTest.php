<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismRefusalException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;

/** An `https` transport in this process. It opens no connection and refuses any other address. */
class AzureRefusalTransport
{
    /** @var resource|null */
    public $context;

    public static string $reply = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($path !== 'https://offline.invalid/openai/v1/chat/completions') {
            throw new LogicException('Another address was asked for.');
        }

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr(self::$reply, $this->position, $count);
        $this->position += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$reply);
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
 * Sends one request. `$whole` answers a request without streaming, `$stream` one with it.
 *
 * @param  array<string, mixed>  $whole
 * @return array{refusal: ?PrismRefusalException, ran: int, events: list<StreamEvent>, response: mixed}
 */
function azureRefusalSend(string $way, bool $v1, array $whole = [], string $stream = ''): array
{
    config()->set('prism.providers.azure', ['api_key' => 'k', 'deployment_name' => 'd', 'url' => $v1 ? 'https://offline.invalid/openai/v1' : 'https://azure.test', 'api_version' => $v1 ? 'v1' : '2024-10-21']);
    $ran = 0;
    // Fakes add up, so each reply starts with its own.
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => ($request->data()['stream'] ?? false) === true
        ? Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(['id' => 'c', 'model' => 'm', 'choices' => [$whole]]));
    $tool = Tool::as('look')->for('t')->using(function () use (&$ran): string {
        $ran++;

        return 'result';
    });
    AzureRefusalTransport::$reply = $stream;

    if ($v1) {
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', AzureRefusalTransport::class);
    }

    $events = [];
    $refusal = $response = null;

    try {
        if ($way === 'structured') {
            $response = Prism::structured()->using('azure', 'm')->withPrompt('GO')->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']))->asStructured();
        } elseif ($way === 'text') {
            $response = Prism::text()->using('azure', 'm')->withPrompt('GO')->withTools([$tool])->asText();
        } else {
            foreach (Prism::text()->using('azure', 'm')->withPrompt('GO')->withTools([$tool])->asStream() as $event) {
                $events[] = $event;
            }
        }
    } catch (PrismRefusalException $e) {
        $refusal = $e;
    } finally {
        if ($v1) {
            stream_wrapper_restore('https');
        }
    }

    return ['refusal' => $refusal, 'ran' => $ran, 'events' => $events, 'response' => $response];
}

/** @param  list<array<string, mixed>>  $choices */
function azureRefusalStream(array $choices, bool $done = true): string
{
    return implode('', array_map(fn (array $choice): string => 'data: '.json_encode(['id' => 'c', 'model' => 'm', 'choices' => [$choice]])."\n\n", $choices)).($done ? "data: [DONE]\n\n" : '');
}

const AZURE_REFUSED_CALL = ['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'look', 'arguments' => '{}']];

dataset('azure addresses', ['a deployment' => [false], 'v1' => [true]]);

it('throws the refusal of a whole reply before its text, its calls and its finish reason', function (string $way, bool $v1, string $finish, string $refusal, ?string $content): void {
    $sent = azureRefusalSend($way, $v1, ['message' => ['content' => $content, 'refusal' => $refusal, 'tool_calls' => [AZURE_REFUSED_CALL]], 'finish_reason' => $finish]);

    expect($sent['refusal']?->refusal())->toBe($refusal)
        ->and($sent['refusal']?->code())->toBe('response_refused')
        ->and($sent['refusal']?->getMessage())->toBe('Azure: response_refused')
        ->and($sent['refusal']?->responseBody)->toBeNull()
        ->and($sent['ran'])->toBe(0);
})->with(['text', 'structured'])->with('azure addresses')->with(['stop', 'length', 'content_filter', 'tool_calls'])->with(['No.', '0'])->with([null, 'Some text']);

it('reads a whole reply whose refusal is empty', function (bool $v1, array $refusal): void {
    $text = azureRefusalSend('text', $v1, ['message' => ['content' => 'Yes', ...$refusal], 'finish_reason' => 'stop']);
    $structured = azureRefusalSend('structured', $v1, ['message' => ['content' => '{"a":"b"}', ...$refusal], 'finish_reason' => 'stop']);

    expect([$text['refusal'], $text['response']->text, $structured['refusal'], $structured['response']->structured])->toBe([null, 'Yes', null, ['a' => 'b']]);
})->with('azure addresses')->with(['absent' => [[]], 'null' => [['refusal' => null]], 'an empty text' => [['refusal' => '']]]);

it('throws the refusal of a stream before its text is completed', function (bool $v1, ?string $finish, bool $done): void {
    $sent = azureRefusalSend('stream', $v1, stream: azureRefusalStream([
        ['delta' => ['content' => 'Provisional'], 'finish_reason' => null],
        ['delta' => ['refusal' => 'Cannot '], 'finish_reason' => null],
        ['delta' => ['refusal' => 'answer.'], 'finish_reason' => $finish],
    ], $done));
    $of = fn (string $class): array => array_values(array_filter($sent['events'], fn (StreamEvent $event): bool => $event instanceof $class));

    expect($sent['refusal']?->refusal())->toBe('Cannot answer.')
        ->and($sent['refusal']?->getMessage())->toBe('Azure: response_refused')
        ->and(array_map(fn (TextDeltaEvent $event): string => $event->delta, $of(TextDeltaEvent::class)))->toBe(['Provisional'])
        ->and($of(TextCompleteEvent::class))->toBe([])
        ->and($of(StreamEndEvent::class))->toBe([]);
})->with('azure addresses')->with([
    'stop' => ['stop', true],
    'length' => ['length', true],
    'the content filter' => ['content_filter', true],
    'the end mark only' => [null, true],
    'no end' => [null, false],
]);

it('runs no tool of a refused stream', function (bool $v1, string $finish, bool $together): void {
    $sent = azureRefusalSend('stream', $v1, stream: azureRefusalStream($together
        ? [['delta' => ['refusal' => 'No.', 'tool_calls' => [AZURE_REFUSED_CALL]], 'finish_reason' => $finish]]
        : [
            ['delta' => ['refusal' => 'No.'], 'finish_reason' => null],
            ['delta' => ['tool_calls' => [AZURE_REFUSED_CALL]], 'finish_reason' => null],
            ['delta' => [], 'finish_reason' => $finish],
        ]));

    expect([$sent['refusal']?->refusal(), $sent['ran']])->toBe(['No.', 0]);
})->with('azure addresses')->with(['stop', 'tool_calls'])->with(['in one piece' => [true], 'in several pieces' => [false]]);

it('ends a stream whose refusal is empty as it says', function (bool $v1, ?string $refusal): void {
    $sent = azureRefusalSend('stream', $v1, stream: azureRefusalStream([
        ['delta' => ['content' => 'Yes', 'refusal' => $refusal], 'finish_reason' => null],
        ['delta' => ['refusal' => $refusal], 'finish_reason' => 'stop'],
    ]));
    $end = end($sent['events']);

    expect($sent['refusal'])->toBeNull()
        ->and($end)->toBeInstanceOf(StreamEndEvent::class)
        ->and($end->finishReason)->toBe(FinishReason::Stop);
})->with('azure addresses')->with([null, '']);

it('throws the refusal of the whole reply that takes the place of an empty stream', function (bool $v1): void {
    $sent = azureRefusalSend('stream', $v1, ['message' => ['content' => 'Some text', 'refusal' => 'No.', 'tool_calls' => [AZURE_REFUSED_CALL]], 'finish_reason' => 'stop'], "data: [DONE]\n\n");

    expect([$sent['refusal']?->refusal(), $sent['ran']])->toBe(['No.', 0])
        ->and(array_filter($sent['events'], fn (StreamEvent $event): bool => $event instanceof TextDeltaEvent || $event instanceof StreamEndEvent))->toBe([]);
})->with('azure addresses');
