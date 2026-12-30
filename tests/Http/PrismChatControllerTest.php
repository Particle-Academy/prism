<?php

namespace Tests\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismServerException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\PrismServer;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Text\PendingRequest;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

it('answers a request that names no model with what is wrong', function (): void {
    $this->postJson('prism/openai/v1/chat/completions', ['messages' => 'no list', 'stream' => 'no yes or no'])
        ->assertStatus(422)
        ->assertExactJson([
            'message' => 'The stream field must be true or false. (and 2 more errors)',
            'errors' => [
                'stream' => ['The stream field must be true or false.'],
                'model' => ['The model field is required.'],
                'messages' => ['The messages field must be an array.'],
            ],
        ]);
});

it('handles chat requests successfully', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $generator->expects('withMessages')
        ->withArgs(fn ($messages): bool => $messages[0] instanceof UserMessage
            && $messages[0]->text() === 'Who are you?')
        ->andReturnSelf();

    $textResponse = new Response(
        steps: collect(),
        text: "I'm Nyx!",
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(10, 10),
        meta: new Meta('cmp_asdf123', 'gpt-4'),
        messages: collect(),
    );

    $generator->expects('asText')
        ->andReturn($textResponse);

    PrismServer::register(
        'nyx',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [[
            'role' => 'user',
            'content' => 'Who are you?',
        ]],
    ]);

    $response->assertOk();

    $json = $response->json();
    expect($json['id'])->toMatch('/^chatcmpl-[A-Za-z0-9]{29}$/');
    unset($json['id']);

    expect($json)->toBe([
        'object' => 'chat.completion',
        'created' => now()->timestamp,
        'model' => 'nyx',
        'usage' => [
            'prompt_tokens' => $textResponse->usage->promptTokens,
            'completion_tokens' => $textResponse->usage->completionTokens,
            'total_tokens' => $textResponse->usage->promptTokens
                    + $textResponse->usage->completionTokens,
        ],
        'choices' => [
            [
                'index' => 0,
                'message' => [
                    'content' => "I'm Nyx!",
                    'role' => 'assistant',
                ],
                'finish_reason' => 'stop',
            ],
        ],
    ]);
});

it('reports cached input inside prompt_tokens like the OpenAI API', function (): void {
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asText')->andReturn(new Response(
        steps: collect(),
        text: "I'm Nyx!",
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(
            promptTokens: 25,
            completionTokens: 94,
            cacheWriteInputTokens: 300,
            cacheReadInputTokens: 12752,
            thoughtTokens: 87,
        ),
        meta: new Meta('cmp_asdf123', 'gpt-4'),
        messages: collect(),
    ));

    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertOk();

    expect($response->json('usage'))->toBe([
        'prompt_tokens' => 13077,
        'completion_tokens' => 94,
        'total_tokens' => 13171,
        'prompt_tokens_details' => ['cached_tokens' => 12752],
        'completion_tokens_details' => ['reasoning_tokens' => 87],
    ]);
});

it('reports a cache read of zero but leaves out details it does not know', function (): void {
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asText')->andReturn(new Response(
        steps: collect(),
        text: "I'm Nyx!",
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(promptTokens: 12, completionTokens: 8, cacheReadInputTokens: 0),
        meta: new Meta('cmp_asdf123', 'gpt-4'),
        messages: collect(),
    ));

    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    expect($response->json('usage'))->toBe([
        'prompt_tokens' => 12,
        'completion_tokens' => 8,
        'total_tokens' => 20,
        'prompt_tokens_details' => ['cached_tokens' => 0],
    ]);
});

it('handles streaming requests', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $generator->expects('withMessages')
        ->withArgs(fn ($messages): bool => $messages[0] instanceof UserMessage
            && $messages[0]->text() === 'Who are you?')
        ->andReturnSelf();

    $event = new TextDeltaEvent(
        id: 'cmp_asdf123',
        timestamp: time(),
        delta: "I'm Nyx!",
        messageId: EventID::generate()
    );

    $generator->expects('asStream')
        ->andReturn((function () use ($event) {
            yield $event;
            yield new StreamEndEvent('evt_end', time(), FinishReason::Stop, new Usage(1, 1));
        })());

    PrismServer::register(
        'nyx',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [[
            'role' => 'user',
            'content' => 'Who are you?',
        ]],
        'stream' => true,
    ]);

    $streamParts = array_filter(explode("\n", $response->streamedContent()));

    $data = json_decode((string) Str::of($streamParts[0])->substr(6), true);
    expect($data['id'])->toMatch('/^chatcmpl-[A-Za-z0-9]{29}$/');
    unset($data['id']);

    expect($data)->toBe([
        'object' => 'chat.completion.chunk',
        'created' => now()->timestamp,
        'model' => 'nyx',
        'choices' => [
            [
                'delta' => [
                    'role' => 'assistant',
                    'content' => "I'm Nyx!",
                ],
            ],
        ],
    ]);

    expect(count($streamParts) > 1)->toBeTrue();
    $lastPart = array_pop($streamParts);
    expect((string) Str::of($lastPart)->substr(6))->toBe('[DONE]');

    $end = json_decode((string) Str::of(array_pop($streamParts))->substr(6), true);
    expect($end['id'])->toBe(json_decode((string) Str::of($streamParts[0])->substr(6), true)['id']);
    unset($end['id']);
    expect($end)->toBe([
        'object' => 'chat.completion.chunk',
        'created' => now()->timestamp,
        'model' => 'nyx',
        'choices' => [['delta' => [], 'finish_reason' => 'stop']],
    ]);
});

it('answers an unknown model with 404 and a fixed message (#150)', function (): void {
    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [[
            'role' => 'user',
            'content' => 'Who are you?',
        ]],
    ]);

    $response->assertNotFound();
    expect($response->json('error'))->toBe([
        'message' => 'The requested model does not exist.',
        'type' => 'invalid_request_error',
        'code' => 'model_not_found',
    ]);
    expect($response->getContent())->not->toContain('PrismServer');
});

it('answers messages it cannot read with 422 and a fixed message (#150)', function (): void {
    PrismServer::register('nyx', fn (): PendingRequest => Mockery::mock(PendingRequest::class));

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'not-a-role', 'content' => 'x']],
    ]);

    $response->assertUnprocessable();
    expect($response->json('error'))->toBe([
        'message' => 'The messages could not be read.',
        'type' => 'invalid_request_error',
        'code' => 'invalid_messages',
    ]);
});

it('never returns an exception message to the caller, and reports it instead (#150)', function (): void {
    Exceptions::fake();
    PrismServer::register('nyx', function (): PendingRequest {
        throw new \RuntimeException('SQLSTATE[28000] password=hunter2 at https://internal.example/v1 /var/www/.env');
    });

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertServerError();
    expect($response->json('error'))->toBe([
        'message' => 'The server could not complete the request.',
        'type' => 'server_error',
        'code' => null,
    ]);
    foreach (['SQLSTATE', 'hunter2', 'internal.example', '.env'] as $secret) {
        expect($response->getContent())->not->toContain($secret);
    }
    Exceptions::assertReported(
        fn (\RuntimeException $e): bool => str_contains($e->getMessage(), 'hunter2')
    );
});

it('still answers a malformed request with 422', function (): void {
    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', ['messages' => 'nope']);

    $response->assertUnprocessable();
});

it('hides provider error details from the caller and reports the exception', function (): void {
    Exceptions::fake();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'error' => ['type' => 'authentication_error', 'message' => 'internal provider detail'],
    ], 401)]);

    PrismServer::register(
        'nyx',
        fn () => Prism::text()->using(Provider::Anthropic, 'claude', ['api_key' => 'secret'])
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertServerError()->assertExactJson([
        'error' => ['message' => 'The server could not complete the request.', 'type' => 'server_error', 'code' => null],
    ]);

    Exceptions::assertReported(
        fn (PrismException $e): bool => str_contains($e->getMessage(), 'internal provider detail')
    );
});

it('does not report a request for an unregistered model', function (): void {
    Exceptions::fake();

    $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ])->assertNotFound();

    Exceptions::assertNothingReported();
});

it('handles multimodal messages with image URL', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $generator->expects('withMessages')
        ->withArgs(function ($messages): bool {
            $message = $messages[0];

            return $message instanceof UserMessage
                && $message->text() === 'What is in this image?'
                && count($message->images()) === 1
                && $message->images()[0]->url() === 'https://example.com/test.jpg'
                && $message->images()[0]->isUrl();
        })
        ->andReturnSelf();

    $textResponse = new Response(
        steps: collect(),
        text: 'I can see a test image.',
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(15, 12),
        meta: new Meta('cmp_image123', 'gpt-4-vision'),
        messages: collect(),
    );

    $generator->expects('asText')
        ->andReturn($textResponse);

    PrismServer::register(
        'vision-model',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'vision-model',
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'What is in this image?'],
                ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/test.jpg']],
            ],
        ]],
    ]);

    $response->assertOk();
    expect($response->json('choices.0.message.content'))->toBe('I can see a test image.');
});

it('handles multimodal messages with base64 image', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $base64Image = base64_encode('fake-image-data');

    $generator->expects('withMessages')
        ->withArgs(function ($messages) use ($base64Image): bool {
            $message = $messages[0];

            return $message instanceof UserMessage
                && $message->text() === 'Analyze this screenshot'
                && count($message->images()) === 1
                && $message->images()[0]->base64() === $base64Image
                && $message->images()[0]->mimeType() === 'image/png'
                && ! $message->images()[0]->isUrl();
        })
        ->andReturnSelf();

    $textResponse = new Response(
        steps: collect(),
        text: 'This appears to be a screenshot.',
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(20, 15),
        meta: new Meta('cmp_base64_123', 'gpt-4-vision'),
        messages: collect(),
    );

    $generator->expects('asText')
        ->andReturn($textResponse);

    PrismServer::register(
        'vision-model',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'vision-model',
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'Analyze this screenshot'],
                ['type' => 'image_url', 'image_url' => ['url' => "data:image/png;base64,{$base64Image}"]],
            ],
        ]],
    ]);

    $response->assertOk();
    expect($response->json('choices.0.message.content'))->toBe('This appears to be a screenshot.');
});

it('handles multimodal messages with multiple images', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $generator->expects('withMessages')
        ->withArgs(function ($messages): bool {
            $message = $messages[0];

            return $message instanceof UserMessage
                && $message->text() === 'Compare these two images'
                && count($message->images()) === 2
                && $message->images()[0]->url() === 'https://example.com/image1.jpg'
                && $message->images()[1]->url() === 'https://example.com/image2.jpg';
        })
        ->andReturnSelf();

    $textResponse = new Response(
        steps: collect(),
        text: 'Both images show different scenes.',
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(25, 18),
        meta: new Meta('cmp_multi123', 'gpt-4-vision'),
        messages: collect(),
    );

    $generator->expects('asText')
        ->andReturn($textResponse);

    PrismServer::register(
        'vision-model',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'vision-model',
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'Compare these two images'],
                ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/image1.jpg']],
                ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/image2.jpg']],
            ],
        ]],
    ]);

    $response->assertOk();
    expect($response->json('choices.0.message.content'))->toBe('Both images show different scenes.');
});

it('handles mixed simple and multimodal messages', function (): void {
    $this->freezeTime();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);

    $generator->expects('withMessages')
        ->withArgs(fn ($messages): bool => count($messages) === 2
            && $messages[0] instanceof UserMessage
            && $messages[0]->text() === 'Hello!'
            && $messages[0]->images() === []
            && $messages[1] instanceof UserMessage
            && $messages[1]->text() === 'What about this image?'
            && count($messages[1]->images()) === 1)
        ->andReturnSelf();

    $textResponse = new Response(
        steps: collect(),
        text: 'Hello! I can see the image you shared.',
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(20, 15),
        meta: new Meta('cmp_mixed123', 'gpt-4-vision'),
        messages: collect(),
    );

    $generator->expects('asText')
        ->andReturn($textResponse);

    PrismServer::register(
        'vision-model',
        fn () => $generator
    );

    /** @var TestResponse */
    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'vision-model',
        'messages' => [
            [
                'role' => 'user',
                'content' => 'Hello!',
            ],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'What about this image?'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/test.jpg']],
                ],
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('choices.0.message.content'))->toBe('Hello! I can see the image you shared.');
});

it('lets the app render Prism Server errors (#150)', function (): void {
    PrismServer::register('nyx', function (): PendingRequest {
        throw new \RuntimeException('internal detail');
    });
    PrismServer::renderErrorsUsing(fn (Throwable $e): JsonResponse => response()->json(['error' => ['message' => 'Try again later.', 'type' => 'app_error']], 503));

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertStatus(503);
    expect($response->json('error'))->toBe(['message' => 'Try again later.', 'type' => 'app_error']);
});

it('keeps the safe default when the renderer returns null (#150)', function (): void {
    PrismServer::renderErrorsUsing(fn (Throwable $e): null => null);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertNotFound();
    expect($response->json('error.code'))->toBe('model_not_found');
});

it('falls back to the safe default when the renderer throws, without leaking either message (#150)', function (): void {
    Exceptions::fake();
    PrismServer::register('nyx', function (): PendingRequest {
        throw new \RuntimeException('provider body password=hunter2');
    });
    PrismServer::renderErrorsUsing(function (Throwable $e): never {
        throw new \LogicException('renderer bug at /var/www/app.php');
    });

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertServerError();
    expect($response->json('error.message'))->toBe('The server could not complete the request.');
    expect($response->getContent())->not->toContain('hunter2');
    expect($response->getContent())->not->toContain('/var/www');
    Exceptions::assertReported(fn (\LogicException $e): bool => str_contains($e->getMessage(), 'renderer bug'));
    Exceptions::assertReported(fn (\RuntimeException $e): bool => str_contains($e->getMessage(), 'hunter2'));
});

it('gives the finish reason in the words of the OpenAI API', function (FinishReason $reason, string $expected): void {
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asText')->andReturn(new Response(
        steps: collect(),
        text: 'Part of a reply',
        finishReason: $reason,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(10, 10),
        meta: new Meta('cmp_asdf123', 'gpt-4'),
        messages: collect(),
    ));
    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertOk();
    expect($response->json('choices.0.finish_reason'))->toBe($expected)
        ->and($response->json('choices.0.message.content'))->toBe('Part of a reply');
})->with([
    'stop' => [FinishReason::Stop, 'stop'],
    'length' => [FinishReason::Length, 'length'],
    'content filter' => [FinishReason::ContentFilter, 'content_filter'],
    'refusal' => [FinishReason::Refusal, 'content_filter'],
]);

it('answers a reply that ended with an error as a server error and reports it', function (): void {
    Exceptions::fake();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asText')->andReturn(new Response(
        steps: collect(),
        text: 'Part of a reply',
        finishReason: FinishReason::Error,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(10, 10),
        meta: new Meta('cmp_asdf123', 'gpt-4'),
        messages: collect(),
    ));
    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
    ]);

    $response->assertServerError();
    expect($response->json('error.message'))->toBe('The server could not complete the request.')
        ->and($response->getContent())->not->toContain('Part of a reply');
    Exceptions::assertReported(PrismServerException::class);
});

it('ends a stream with one error event when the reply failed', function (array $events): void {
    Exceptions::fake();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asStream')->andReturn((function () use ($events) {
        yield new TextDeltaEvent(EventID::generate(), now()->timestamp, 'First part', 'msg_1');
        yield from $events;
    })());
    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
        'stream' => true,
    ]);

    $output = $response->streamedContent();
    expect($output)->toContain('First part')
        ->not->toContain('synthetic provider detail');
    expect($output)->not->toContain('Late part');
    expect(substr_count((string) $output, 'data: {"error":'))->toBe(1)
        ->and($output)->toEndWith('data: {"error":{"message":"The server could not complete the request.","type":"server_error","code":null}}'."\n\ndata: [DONE]\n");
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(PrismServerException::class);
})->with([
    'error event and end' => [[
        new ErrorEvent('evt_1', 1, 'overloaded', 'synthetic provider detail', false),
        new TextDeltaEvent('evt_2', 1, 'Late part', 'msg_1'),
        new StreamEndEvent('evt_3', 1, FinishReason::Error, new Usage(1, 1)),
    ]],
    'error event alone' => [[
        new ErrorEvent('evt_1', 1, 'overloaded', 'synthetic provider detail', false),
    ]],
    'end with an error alone' => [[
        new StreamEndEvent('evt_3', 1, FinishReason::Error, new Usage(1, 1)),
    ]],
    'no end at all' => [[]],
]);

it('goes on with a stream after an error event it recovers from', function (): void {
    Exceptions::fake();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asStream')->andReturn((function () {
        yield new ErrorEvent('evt_1', 1, 'stream_open_failed', 'synthetic provider detail', true);
        yield new TextDeltaEvent('evt_2', 1, 'Whole reply', 'msg_1');
        yield new StreamEndEvent('evt_3', 1, FinishReason::Stop, new Usage(1, 1));
    })());
    PrismServer::register('nyx', fn () => $generator);

    $response = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
        'stream' => true,
    ]);

    $output = $response->streamedContent();
    expect($output)->toContain('Whole reply')
        ->not->toContain('synthetic provider detail');
    expect($output)->not->toContain('data: {"error":');
    expect($output)->toEndWith('"choices":[{"delta":{},"finish_reason":"stop"}]}'."\n\ndata: [DONE]\n");
    Exceptions::assertNothingReported();
});

it('ends a stream with a last chunk that says why the reply ended', function (FinishReason $reason, string $expected): void {
    Exceptions::fake();
    $generator = Mockery::mock(PendingRequest::class);
    $generator->allows('tools')->andReturn([]);
    $generator->expects('withMessages')->andReturnSelf();
    $generator->expects('asStream')->andReturn((function () use ($reason) {
        yield new TextDeltaEvent('evt_1', 1, 'Part of a reply', 'msg_1');
        yield new StreamEndEvent('evt_2', 1, $reason, new Usage(1, 1));
    })());
    PrismServer::register('nyx', fn () => $generator);

    $output = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
        'stream' => true,
    ])->streamedContent();

    expect(substr_count((string) $output, '"finish_reason"'))->toBe(1)
        ->and($output)->toContain('Part of a reply')
        ->and($output)->toEndWith('"choices":[{"delta":{},"finish_reason":"'.$expected.'"}]}'."\n\ndata: [DONE]\n");
    Exceptions::assertNothingReported();
})->with([
    'stop' => [FinishReason::Stop, 'stop'],
    'length' => [FinishReason::Length, 'length'],
    'content filter' => [FinishReason::ContentFilter, 'content_filter'],
    'refusal' => [FinishReason::Refusal, 'content_filter'],
]);

it('gives an Azure stream that ran out of tokens before any text as cut off', function (): void {
    Exceptions::fake();
    config()->set('prism.providers.azure.url', 'https://azure.test/openai');
    config()->set('prism.providers.azure.api_key', 'not-a-key');
    Http::preventStrayRequests();
    Http::fake(['azure.test/*' => Http::response(
        'data: {"id":"c1","model":"gpt-4o","choices":[{"index":0,"delta":{"role":"assistant","content":""},"finish_reason":null}]}'."\n\n"
        .'data: {"id":"c1","model":"gpt-4o","choices":[{"index":0,"delta":{},"finish_reason":"length"}]}'."\n\n"
        ."data: [DONE]\n\n",
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);
    PrismServer::register('nyx', fn () => Prism::text()->using('azure', 'gpt-4o'));

    $output = $this->postJson('prism/openai/v1/chat/completions', [
        'model' => 'nyx',
        'messages' => [['role' => 'user', 'content' => 'Who are you?']],
        'stream' => true,
    ])->streamedContent();

    expect($output)->toEndWith('"choices":[{"delta":{},"finish_reason":"length"}]}'."\n\ndata: [DONE]\n")
        ->and($output)->not->toContain('data: {"error":');
    Exceptions::assertNothingReported();
});
