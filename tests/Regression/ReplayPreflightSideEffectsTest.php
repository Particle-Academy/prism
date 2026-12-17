<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplayPreflight;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/*
 * The check run before a tool executes builds the provider's request and
 * nothing else: whatever the conversation holds (remote images and documents,
 * tool result artifacts), it fetches nothing, sends nothing and dispatches no
 * event, for every handler that resolves approvals.
 */

dataset('replay preflight handlers', function (): array {
    $handlers = [];

    foreach ([
        'anthropic' => ['Anthropic', ['Text', 'Structured', 'Stream']],
        'azure' => ['Azure', ['Text', 'Stream']],
        'deepseek' => ['DeepSeek', ['Text', 'Stream']],
        'gemini' => ['Gemini', ['Text', 'Structured', 'Stream']],
        'groq' => ['Groq', ['Text', 'Stream']],
        'mistral' => ['Mistral', ['Text', 'Structured', 'Stream']],
        'ollama' => ['Ollama', ['Text', 'Stream']],
        'openai' => ['OpenAI', ['Text', 'Structured', 'Stream', 'ChatCompletions\\Text', 'ChatCompletions\\Stream']],
        'openrouter' => ['OpenRouter', ['Text', 'Structured', 'Stream']],
        'qwen' => ['Qwen', ['Text', 'Stream']],
        'requesty' => ['Requesty', ['Text', 'Structured', 'Stream']],
        'vertex' => ['Vertex', ['Text', 'Structured', 'Stream']],
        'xai' => ['XAI', ['Text', 'Stream']],
        'z' => ['Z', ['Text', 'Stream']],
    ] as $provider => [$namespace, $classes]) {
        foreach ($classes as $class) {
            $handler = "Prism\\Prism\\Providers\\{$namespace}\\Handlers\\{$class}";
            $handlers["{$provider} {$class}"] = [$provider, $handler];
        }
    }

    return $handlers;
});

it('fetches, sends and dispatches nothing while it checks a request', function (string $provider, string $handler): void {
    expect(class_exists($handler))->toBeTrue();

    Http::fake();
    Http::preventStrayRequests();
    Event::fake();

    $messages = [
        new UserMessage('Look at these', [
            Image::fromUrl('https://media.example.test/picture.png'),
            Document::fromUrl('https://media.example.test/paper.pdf'),
        ]),
        new AssistantMessage('', [new ToolCall('call_1', 'lookup', ['q' => 'x'])]),
        new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'x'], 'found', null, [
            new Artifact(base64_encode('png-bytes'), 'image/png'),
        ])]),
        new UserMessage('And now?'),
    ];

    $request = str_ends_with($handler, '\\Structured')
        ? Prism::structured()->using($provider, 'm')->withSchema(new ObjectSchema('a', 'A', [new StringSchema('a', 'A')], ['a']))->withMessages($messages)->toRequest()
        : Prism::text()->using($provider, 'm')->withMessages($messages)->toRequest();

    ReplayPreflight::check($handler, $request);

    expect(Http::recorded())->toHaveCount(0);
    Event::assertNothingDispatched();
})->with('replay preflight handlers');

it('builds nothing for a handler outside the package', function (): void {
    $request = Prism::text()->using('anthropic', 'm')->withMessages([new UserMessage('hi')])->toRequest();

    ReplayPreflight::check('App\\Handlers\\Text', $request);

    expect(true)->toBeTrue();
});
