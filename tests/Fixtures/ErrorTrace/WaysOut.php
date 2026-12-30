<?php

declare(strict_types=1);

namespace Tests\Fixtures\ErrorTrace;

use Closure;
use Generator;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as HttpRequest;
use Illuminate\Broadcasting\Channel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server\Tool as McpTool;
use LogicException;
use Prism\Prism\Audio\ProviderIdResponse;
use Prism\Prism\Audio\SpeechToTextAsyncRequest;
use Prism\Prism\Audio\SpeechToTextRequest;
use Prism\Prism\Audio\TextResponse as AudioTextResponse;
use Prism\Prism\Batch\PendingRequest as PendingBatch;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Contracts\Thread;
use Prism\Prism\Events\Broadcasting\StreamStartBroadcast;
use Prism\Prism\Events\Telemetry\GenerationFailed;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\PrismServer;
use Prism\Prism\Files\PendingRequest as PendingFiles;
use Prism\Prism\Models\ListModelsRequest;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\PendingRequest as PendingStructured;
use Prism\Prism\Support\CachedContentSends;
use Prism\Prism\Support\ConnectionErrors;
use Prism\Prism\Support\HostResolver;
use Prism\Prism\Text\PendingRequest;
use Prism\Prism\Text\PendingRequest as PendingText;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Every way an error gets from Prism to the app, with an error of the provider
 * and one of the app's own code. Each case is the call, the answers it gets,
 * and the errors the app then has: where each came, and its class.
 */
final class WaysOut
{
    private const REFUSED = ['type' => 'error', 'error' => ['type' => 'made_up', 'message' => 'no']];

    /** The providers with a list of models. */
    public const LISTS_MODELS = [
        'anthropic', 'azure', 'deepseek', 'elevenlabs', 'gemini', 'groq', 'mistral', 'ollama', 'openai', 'openrouter', 'qwen', 'replicate', 'requesty', 'xai',
    ];

    public static function configure(): void
    {
        FilesAndBatch::configure();

        foreach (['mistral', 'gemini', 'openrouter'] as $provider) {
            config()->set("prism.providers.{$provider}.api_key", Attempt::KEY);
            config()->set("prism.providers.{$provider}.url", Attempt::URL);
        }

        resolve(PrismManager::class)->extend('own', static fn (): Provider => self::ownProvider());
        config()->set('prism.providers.failing.api_key', Attempt::KEY);
        resolve(PrismManager::class)->extend('failing', static fn ($app, array $config): Provider => Seen::fail());
    }

    /** @return array<string, array{Closure(): mixed, list<Closure>, list<string>}> */
    public static function cases(): array
    {
        $refused = [Seen::answer(self::REFUSED, 401)];
        $answered = [Seen::answer(self::reply())];
        $streamed = [Seen::answer(self::stream())];
        $cases = [];

        foreach (self::LISTS_MODELS as $name) {
            $cases["listModels: {$name} has a key that is no header"] = [
                static fn (): array => Prism::provider($name, ['api_key' => "made\nup", 'url' => 'https://'.$name.'.test/openai/v1'])
                    ->listModels((new ListModelsRequest)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])),
                [],
                ['left InvalidArgumentException'],
            ];
        }

        foreach (self::sending() as $name => [$request, $method, $given]) {
            $cases["{$name}: the provider refuses"] = [static fn (): mixed => self::read($request()->{$method}(...$given)), $refused, ['left PrismException']];
            $cases["{$name}: the app's own code fails"] = [
                static fn (): mixed => self::read($request()->withClientRetry(2, 0, static fn () => Seen::fail())->{$method}(...$given)),
                $refused,
                ['left LogicException'],
            ];
        }

        foreach (self::building() as $name => $build) {
            $cases["{$name}: the app's own code fails"] = [$build, [], ['left LogicException']];
        }

        return $cases + [
            // Text
            'asText: the callback for the end fails' => [static fn (): Response => self::text()->asText(static fn () => Seen::fail()), $answered, ['left LogicException']],
            'asText: the callback for the end makes a request that fails' => [
                static function (): void {
                    self::telemetry();
                    self::text()->asText(static fn () => Http::createPendingRequest()->withToken(Attempt::KEY)->throw()->get(Attempt::URL.'/other'));
                },
                [Seen::answer(self::reply()), Seen::answer('no', 500)],
                ['GenerationFailed RequestException', 'left PrismException'],
            ],
            'asText: a tool fails' => [
                static fn (): Response => self::text()->withTools([self::tool()->withoutErrorHandling()])->withMaxSteps(2)->asText(),
                [Seen::answer(self::reply(['type' => 'tool_use', 'id' => 'c1', 'name' => 'look', 'input' => ['what' => Attempt::KEY]], 'tool_use'))],
                ['left LogicException'],
            ],
            'asText: the condition for an approval fails' => [
                static fn (): Response => self::text()->withTools([self::tool()->requiresApproval(static fn () => Seen::fail())])->withMaxSteps(2)->asText(),
                [Seen::answer(self::reply(['type' => 'tool_use', 'id' => 'c1', 'name' => 'look', 'input' => ['what' => Attempt::KEY]], 'tool_use'))],
                ['left LogicException'],
            ],
            'asText: the admission of a step fails' => [
                static fn (): Response => self::text()->withTools([self::tool()])->withStepAdmission(static fn () => Seen::fail())->withMaxSteps(2)->asText(),
                [Seen::answer(self::reply(['type' => 'tool_use', 'id' => 'c1', 'name' => 'look', 'input' => ['what' => Attempt::KEY]], 'tool_use'))],
                ['left LogicException'],
            ],
            'asText: a listener for telemetry fails' => [
                static function (): void {
                    self::telemetry();
                    Event::listen(GenerationStarted::class, static fn () => Seen::fail());
                    self::text()->asText();
                },
                $answered,
                ['reported LogicException'],
            ],
            'asText: telemetry gets the error' => [
                static function (): void {
                    self::telemetry();
                    self::text()->asText();
                },
                $refused,
                ['GenerationFailed RequestException', 'left PrismException'],
            ],
            'asStream: telemetry gets the error' => [
                static function (): void {
                    self::telemetry();
                    self::read(self::text()->asStream());
                },
                $refused,
                ['GenerationFailed RequestException', 'left PrismException'],
            ],
            'asStream: the reader throws an error of another call into the stream' => [
                static function (): void {
                    $stream = self::text()->asStream();
                    $stream->current();

                    try {
                        self::tool()->withoutErrorHandling()->handle(what: Attempt::KEY);
                    } catch (LogicException $error) {
                        $stream->throw($error);
                    }
                },
                $streamed,
                ['left LogicException'],
            ],
            'asEventStreamResponse: the provider refuses' => [static fn () => self::send(static fn (): StreamedResponse => self::text()->asEventStreamResponse()), $refused, ['reported PrismException']],
            'asEventStreamResponse: the callback for the end fails' => [static fn () => self::send(static fn (): StreamedResponse => self::text()->asEventStreamResponse(static fn () => Seen::fail())), $streamed, ['left LogicException']],
            'asDataStreamResponse: the provider refuses' => [static fn () => self::send(static fn (): StreamedResponse => self::text()->asDataStreamResponse()), $refused, ['reported PrismException']],
            'asDataStreamResponse: the callback for the end fails' => [static fn () => self::send(static fn (): StreamedResponse => self::text()->asDataStreamResponse(static fn () => Seen::fail())), $streamed, ['left LogicException']],
            'asBroadcast: the provider refuses' => [static fn () => self::text()->asBroadcast(new Channel('c')), $refused, ['left PrismException']],
            'asBroadcast: the callback for the end fails' => [static fn () => self::text()->asBroadcast(new Channel('c'), static fn () => Seen::fail()), $streamed, ['left LogicException']],
            'asBroadcast: the callback after an error fails' => [
                static fn () => self::text()->asBroadcast(new Channel('c'), static fn () => Seen::fail()),
                $refused,
                ['reported LogicException', 'left PrismException'],
            ],
            'asBroadcast: the broadcast fails' => [
                static function (): void {
                    Event::listen(StreamStartBroadcast::class, static fn () => Seen::fail());
                    self::text()->asBroadcast(new Channel('c'));
                },
                $streamed,
                ['left LogicException'],
            ],

            // Models, media, and what a provider has of its own
            'listModels: the provider refuses' => [static fn (): array => Prism::provider('openai')->listModels((new ListModelsRequest)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])), $refused, ['left ModelListingAuthenticationException']],
            'listModels: the answer is no list' => [static fn (): array => Prism::provider('openai')->listModels(), [Seen::answer(['data' => 'no'])], ['left ModelListingException']],
            'listModels: the provider has none' => [static fn (): array => self::ownProvider()->listModels((new ListModelsRequest)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])), [], ['left UnsupportedModelListingException']],
            'listModels: Azure has none at this address' => [
                static fn (): array => Prism::provider('azure', ['api_key' => Attempt::KEY, 'url' => 'https://azure.test/openai'])->listModels((new ListModelsRequest)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])),
                [],
                ['left UnsupportedModelListingException'],
            ],
            "listModels: the app's own code fails" => [
                static fn (): array => Prism::provider('openai')->listModels((new ListModelsRequest)->withClientRetry(2, 0, static fn () => Seen::fail())),
                $refused,
                ['left LogicException'],
            ],
            'cache: there is nothing to cache' => [static fn () => Prism::provider('gemini')->cache('m', systemPrompts: []), [], ['left PrismException']],
            'cache: the provider refuses' => [static fn () => Prism::provider('gemini')->cache('m', systemPrompts: [Attempt::PROMPT]), $refused, ['left PrismException']],
            "cache: the app's own code fails" => [
                static function (): void {
                    Http::globalRequestMiddleware(static fn () => Seen::fail());
                    Prism::provider('gemini')->cache('m', systemPrompts: [Attempt::PROMPT]);
                },
                [],
                ['left LogicException'],
            ],
            'ocr: the provider refuses' => [static fn () => Prism::provider('mistral')->ocr('m', Document::fromUrl(Attempt::URL.'/a.pdf')), $refused, ['left RequestException']],
            'ocr: the document has no url' => [static fn () => Prism::provider('mistral')->ocr('m', Document::fromText(Attempt::PROMPT)), [], ['left PrismException']],
            "ocr: the app's own code fails" => [
                static function (): void {
                    Http::globalRequestMiddleware(static fn () => Seen::fail());
                    Prism::provider('mistral')->ocr('m', Document::fromUrl(Attempt::URL.'/a.pdf'));
                },
                [],
                ['left LogicException'],
            ],
            'fetchUrlContent: the server refuses' => [static fn (): Image => Image::fromUrl(Attempt::URL.'/a.png?key='.Attempt::KEY)->fetchUrlContent(), $refused, ['left PrismException']],
            "fetchUrlContent: the app's own code fails" => [
                static function (): void {
                    Http::globalRequestMiddleware(static fn () => Seen::fail());
                    Image::fromUrl(Attempt::URL.'/a.png?key='.Attempt::KEY)->fetchUrlContent();
                },
                [],
                ['left LogicException'],
            ],
            'fetchPublicUrlContent: the server refuses' => [
                static function (): void {
                    self::resolveHostsWith(static fn (): array => ['93.184.216.34']);
                    Image::fromUrl(Attempt::URL.'/a.png?key='.Attempt::KEY)->fetchPublicUrlContent();
                },
                $refused,
                ['left PrismException'],
            ],
            "fetchPublicUrlContent: the app's own code fails" => [
                static function (): void {
                    self::resolveHostsWith(static fn () => Seen::fail());
                    Image::fromUrl(Attempt::URL.'/a.png?key='.Attempt::KEY)->fetchPublicUrlContent();
                },
                [],
                ['left LogicException'],
            ],

            // Tools
            'handle: the tool fails' => [static fn (): string|\Prism\Prism\ValueObjects\ToolOutput|\Prism\Prism\ValueObjects\ToolError => self::tool()->withoutErrorHandling()->handle(what: Attempt::KEY), [], ['left LogicException']],
            'handle: the tool gives no text' => [static fn (): string|\Prism\Prism\ValueObjects\ToolOutput|\Prism\Prism\ValueObjects\ToolError => self::tool()->using(static fn (string $what): array => [$what])->withoutErrorHandling()->handle(what: Attempt::KEY), [], ['left PrismException']],
            'handle: the answer to an error fails' => [static fn (): string|\Prism\Prism\ValueObjects\ToolOutput|\Prism\Prism\ValueObjects\ToolError => self::tool()->failed(static fn () => Seen::fail())->handle(what: Attempt::KEY), [], ['left LogicException']],
            'handle: the answer to an error gets it' => [
                static fn (): string|\Prism\Prism\ValueObjects\ToolOutput|\Prism\Prism\ValueObjects\ToolError => self::tool()->failed(static function (Throwable $error): string {
                    Seen::see('handed', $error);

                    return 'no';
                })->handle(what: Attempt::KEY),
                [],
                ['handed LogicException'],
            ],
            'handle: the answer of the app to every error gets it, and fails' => [
                static function (): void {
                    Prism::handleToolErrorsUsing(static function (Throwable $error): never {
                        Seen::see('handed', $error);
                        Seen::fail();
                    });

                    try {
                        self::tool()->using(static fn (string $what): string => throw new RuntimeException('The tool failed.'))->handle(what: Attempt::KEY);
                    } finally {
                        Prism::handleToolErrorsUsing(null);
                    }
                },
                [],
                ['handed RuntimeException', 'reported LogicException', 'reported RuntimeException'],
            ],
            'needsApproval: the condition fails' => [static fn (): bool => self::tool()->requiresApproval(static fn () => Seen::fail())->needsApproval(['what' => Attempt::KEY]), [], ['left LogicException']],
            '__invoke: the tool of an MCP server fails' => [static fn (): string => (new LaravelMcpTool(self::mcpTool()))(what: Attempt::KEY), [], ['left LogicException']],

            // Prism Server
            'server: the provider refuses' => [static fn () => self::serve('openrouter'), $refused, ['rendered PrismException', 'reported PrismException']],
            'server: the reply ends with an error' => [static fn () => self::serve('openrouter'), [Seen::answer(self::chatReply('error'))], ['rendered PrismServerException', 'reported PrismServerException']],
            "server: the app's own code fails" => [static fn () => self::serve('failing'), [], ['rendered LogicException', 'reported LogicException']],
            'server: the renderer fails' => [static fn () => self::serve('openrouter', rendererFails: true), $refused, ['rendered PrismException', 'reported LogicException', 'reported PrismException']],
            'server: the provider refuses a stream' => [static fn () => self::serve('openrouter', stream: true), $refused, ['reported PrismException']],

            // What the app's own middleware of the HTTP client sees
            'middleware: a redirect to another origin' => [
                static function (): void {
                    Seen::watchClients();
                    self::text()->asText();
                },
                [static fn () => Factory::response('', 302, ['Location' => 'https://elsewhere.test/'])],
                ['middleware PrismUrlRefused', 'left PrismUrlRefused'],
            ],
            'middleware: a passed deadline' => [
                static function (): void {
                    $now = 0.0;
                    StreamDeadline::useClock(static function () use (&$now): float {
                        return $now += 100.0;
                    });
                    Seen::watchClients();

                    try {
                        self::read(self::text()->withClientOptions(['stream_deadline' => 5])->asStream());
                    } finally {
                        StreamDeadline::useClock(null);
                    }
                },
                [],
                ['middleware PrismStreamDeadlineExceededException', 'left PrismStreamDeadlineExceededException'],
            ],
            'middleware: a deadline that is no number' => [
                static function (): void {
                    Seen::watchClients();
                    self::read(self::text()->withClientOptions(['stream_deadline' => 'soon'])->asStream());
                },
                [],
                ['middleware PrismInvalidStreamDeadlineException', 'left PrismInvalidStreamDeadlineException'],
            ],
            'middleware: a download has no connection' => [
                static function (): void {
                    Seen::watchClients();
                    Image::fromUrl(Attempt::URL.'/a.png?key='.Attempt::KEY)->fetchUrlContent();
                },
                [static fn (): Closure => Factory::failedConnection('cURL error 7: Failed to connect')],
                ['middleware ConnectException', 'left ConnectionException'],
            ],
            'middleware: a checked download has no connection' => [
                static function (): void {
                    Seen::watchClients();
                    self::resolveHostsWith(static fn (): array => ['93.184.216.34']);
                    Image::fromUrl('https://media.test/a.png?key='.Attempt::KEY)->fetchPublicUrlContent();
                },
                [static fn (): Closure => Factory::failedConnection('cURL error 7: Failed to connect')],
                ['middleware ConnectException', 'left PrismException'],
            ],
            'middleware: a download of Replicate has no connection' => [
                static function (): void {
                    Seen::watchClients();
                    Prism::image()->using('replicate', 'm/m', ['api_key' => Attempt::KEY, 'url' => 'https://replicate.test/v1'])->withPrompt(Attempt::PROMPT)->generate();
                },
                [
                    Seen::answer(['id' => 'p', 'status' => 'succeeded', 'output' => ['https://replicate.delivery/a.png?key='.Attempt::KEY], 'metrics' => []]),
                    static fn (): Closure => Factory::failedConnection('cURL error 7: Failed to connect'),
                ],
                ['middleware ConnectException'],
            ],
            'middleware: a reason that is no error' => [static fn () => self::rejectWithText(ConnectionErrors::middleware(), []), [], ['left RuntimeException']],
            'middleware: a reason that is no error, in a stream' => [
                static fn () => self::rejectWithText(StreamDeadline::middleware(), ['stream' => true, StreamDeadline::OPTION => 5]),
                [],
                ['left RuntimeException'],
            ],
            'middleware: a cached resource whose credential changed' => [
                static function (): void {
                    $sends = new CachedContentSends;
                    $sends->guard('cachedContents/a', static fn (): bool => false);
                    $request = new HttpRequest('POST', Attempt::URL, ['x-api-key' => Attempt::KEY], '{"cachedContent":"cachedContents/a"}');
                    $sends->middleware()(static fn (): PromiseInterface => Create::promiseFor(null))($request, []);
                },
                [],
                ['left PrismCachedContentRefusedException'],
            ],
            'middleware: no connection' => [
                static function (): void {
                    Seen::watchClients();
                    self::text()->asText();
                },
                [static fn (): Closure => Factory::failedConnection('cURL error 7: Failed to connect')],
                ['middleware ConnectException', 'left ConnectionException'],
            ],
        ];
    }

    /** @return array<string, array{Closure(): object, string, list<mixed>}> a request, the method that sends it, and what that is given */
    private static function sending(): array
    {
        $files = static fn (): PendingFiles => FilesAndBatch::files('openai')->withProviderOptions(['purpose' => 'batch']);
        $batches = static fn (): PendingBatch => FilesAndBatch::batch('openai');
        $structured = static fn (): PendingStructured => self::structured();
        $sound = static fn (): Audio => Audio::fromBase64(base64_encode(Attempt::FILE_CONTENT), 'audio/mpeg');

        return [
            'text generate' => [self::text(...), 'generate', []],
            'text asText' => [self::text(...), 'asText', []],
            'text asStream' => [self::text(...), 'asStream', []],
            'structured generate' => [$structured, 'generate', []],
            'structured asStructured' => [$structured, 'asStructured', []],
            'embeddings generate' => [static fn () => Prism::embeddings()->using('openai', 'm')->fromInput(Attempt::PROMPT), 'generate', []],
            'embeddings asEmbeddings' => [static fn () => Prism::embeddings()->using('openai', 'm')->fromInput(Attempt::PROMPT), 'asEmbeddings', []],
            'images generate' => [static fn () => Prism::image()->using('openai', 'm')->withPrompt(Attempt::PROMPT), 'generate', []],
            'moderation asModeration' => [static fn () => Prism::moderation()->using('openai', 'm')->withInput(Attempt::PROMPT), 'asModeration', []],
            'fim asText' => [static fn () => Prism::fim()->using('mistral', 'm')->withPrompt(Attempt::PROMPT), 'asText', []],
            'fim generate' => [static fn () => Prism::fim()->using('mistral', 'm')->withPrompt(Attempt::PROMPT), 'generate', []],
            'audio asAudio' => [static fn () => Prism::audio()->using('openai', 'm')->withInput(Attempt::PROMPT)->withVoice('v'), 'asAudio', []],
            'audio asText' => [static fn () => Prism::audio()->using('openai', 'm')->withInput($sound()), 'asText', []],
            // No provider of Prism has these two.
            'audio asTextProviderId' => [static fn () => Prism::audio()->using('own', 'm')->withInput($sound()), 'asTextProviderId', []],
            'audio asTextAsync' => [static fn () => Prism::audio()->using('own', 'm')->withInput('id_1'), 'asTextAsync', []],
            'files upload' => [$files, 'upload', [Attempt::FILE_CONTENT, 'a.txt']],
            'files list' => [$files, 'list', [5]],
            'files getMetadata' => [$files, 'getMetadata', ['file_1']],
            'files delete' => [$files, 'delete', ['file_1']],
            'files download' => [$files, 'download', ['file_1']],
            'batch create' => [$batches, 'create', [null, 'file_1']],
            'batch retrieve' => [$batches, 'retrieve', ['batch_1']],
            'batch list' => [$batches, 'list', [5]],
            'batch getResults' => [$batches, 'getResults', ['batch_1']],
            'batch cancel' => [$batches, 'cancel', ['batch_1']],
        ];
    }

    /** @return array<string, Closure(): mixed> calls that send nothing and run code of the app */
    private static function building(): array
    {
        $thread = new class implements Thread
        {
            public function messages(): iterable
            {
                Seen::fail();
            }
        };
        $schema = new class implements Schema
        {
            public function name(): string
            {
                return 'what';
            }

            public function toArray(): array
            {
                Seen::fail();
            }
        };
        $threaded = static fn (): PendingText => Prism::text()->using('openai', 'm')->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])->withThread($thread);
        $withSchema = static fn (): PendingText => self::text()->withTools([(new Tool)->as('look')->for('Looks')->withParameter($schema)->using(static fn (string $what): string => $what)]);

        return [
            'text toRequest' => static fn (): Request => $threaded()->toRequest(),
            'text toolResultPairing' => static fn (): string => $threaded()->toolResultPairing(),
            'text asText before the request' => static fn (): Response => $threaded()->asText(),
            'text asStream before the request' => static fn (): mixed => self::read($threaded()->asStream()),
            'structured toRequest' => static fn (): \Prism\Prism\Structured\Request => self::structured()->withPrompt('')->withThread($thread)->toRequest(),
            'structured toolResultPairing' => static fn (): string => self::structured()->withPrompt('')->withThread($thread)->toolResultPairing(),
            'structured asStructured before the request' => static fn (): \Prism\Prism\Structured\Response => self::structured()->withPrompt('')->withThread($thread)->asStructured(),
            'whenProvider' => static fn (): PendingRequest => self::text()->whenProvider('anthropic', static fn () => Seen::fail()),
            'using' => static fn () => Prism::text()->using('failing', 'm'),
            'usingProviderConfig' => static function (): void {
                $request = Prism::text()->using('own', 'm');
                resolve(PrismManager::class)->extend('own', static fn ($app, array $config): Provider => Seen::fail(), replace: true);

                try {
                    $request->usingProviderConfig(['api_key' => Attempt::KEY]);
                } finally {
                    resolve(PrismManager::class)->extend('own', static fn (): Provider => self::ownProvider(), replace: true);
                }
            },
            'resolve' => static fn () => resolve(PrismManager::class)->resolve('failing', ['api_key' => Attempt::KEY]),
            'provider' => static fn (): Provider => Prism::provider('failing', ['api_key' => Attempt::KEY]),
            'projectPayload of OpenAI' => static fn (): ?array => Prism::provider('openai')->projectPayload($withSchema()->toRequest(), 'text'),
            'projectPayload of Anthropic' => static fn (): ?array => Prism::provider('anthropic')->projectPayload($withSchema()->toRequest(), 'text'),
        ];
    }

    private static function text(): PendingText
    {
        return Prism::text()->using('anthropic', 'm')->withPrompt(Attempt::PROMPT)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]]);
    }

    private static function structured(): PendingStructured
    {
        return Prism::structured()->using('openai', 'm')->withPrompt(Attempt::PROMPT)
            ->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]])
            ->withSchema(new ObjectSchema('a', 'b', [new StringSchema('c', 'd')]));
    }

    private static function tool(): Tool
    {
        return (new Tool)->as('look')->for('Looks')->withStringParameter('what', 'What')->using(static fn (string $what): string => Seen::fail());
    }

    private static function mcpTool(): McpTool
    {
        return new class extends McpTool
        {
            protected string $name = 'look';

            protected string $description = 'Looks';

            public function handle(): never
            {
                Seen::fail();
            }
        };
    }

    private static function ownProvider(): Provider
    {
        return new class extends Provider
        {
            use InitializesClient;

            #[\Override]
            public function speechToTextProviderId(SpeechToTextRequest $request): ProviderIdResponse
            {
                $this->postTo($request);
            }

            #[\Override]
            public function speechToTextAsync(SpeechToTextAsyncRequest $request): AudioTextResponse
            {
                $this->postTo($request);
            }

            private function postTo(SpeechToTextRequest|SpeechToTextAsyncRequest $request): never
            {
                $this->baseClient()->withToken(Attempt::KEY)
                    ->retry(...StreamDeadline::retryArguments($request->clientRetry()))
                    ->post(Attempt::URL.'/own');
            }
        };
    }

    /** @param array<string, mixed> $options */
    private static function rejectWithText(callable $middleware, array $options): void
    {
        $send = $middleware(static fn (): PromiseInterface => Create::rejectionFor('no'));
        $send(new HttpRequest('GET', Attempt::URL, ['x-api-key' => Attempt::KEY]), $options)->wait();
    }

    private static function telemetry(): void
    {
        config()->set('prism.telemetry.enabled', true);
        config()->set('prism.telemetry.capture_content', true);
        Event::listen(GenerationFailed::class, static fn (GenerationFailed $event) => Seen::see('GenerationFailed', $event->exception));
    }

    /** @param Closure(): list<string> $addresses */
    private static function resolveHostsWith(Closure $addresses): void
    {
        app()->instance(HostResolver::class, new readonly class($addresses) implements HostResolver
        {
            public function __construct(private Closure $addresses) {}

            public function resolve(string $host): array
            {
                return ($this->addresses)();
            }
        });
    }

    private static function serve(string $provider, bool $stream = false, bool $rendererFails = false): void
    {
        PrismServer::register('m', static fn (): PendingText => Prism::text()->using($provider, 'm'));
        PrismServer::renderErrorsUsing(static function (Throwable $error) use ($rendererFails): null {
            Seen::see('rendered', $error);

            return $rendererFails ? Seen::fail() : null;
        });

        try {
            $response = test()->postJson('prism/openai/v1/chat/completions', ['model' => 'm', 'stream' => $stream, 'messages' => [['role' => 'user', 'content' => 'go']]]);

            if ($stream) {
                $response->streamedContent();
            }
        } finally {
            PrismServer::renderErrorsUsing(null);
        }
    }

    /** @param Closure(): StreamedResponse $response */
    private static function send(Closure $response): void
    {
        ob_start();

        try {
            $response()->sendContent();
        } finally {
            ob_end_clean();
        }
    }

    private static function read(mixed $result): mixed
    {
        return $result instanceof Generator ? iterator_to_array($result, false) : $result;
    }

    /**
     * @param  array<string, mixed>|null  $content
     * @return array<string, mixed>
     */
    private static function reply(?array $content = null, string $reason = 'end_turn'): array
    {
        return [
            'id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'stop_reason' => $reason,
            'content' => [$content ?? ['type' => 'text', 'text' => 'a']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ];
    }

    /** @return array<string, mixed> */
    private static function chatReply(string $reason): array
    {
        return [
            'id' => 'm1', 'model' => 'm', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
            'choices' => [['index' => 0, 'finish_reason' => $reason, 'message' => ['role' => 'assistant', 'content' => 'a']]],
        ];
    }

    private static function stream(): string
    {
        return implode('', array_map(static fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", [
            ['type' => 'message_start', 'message' => ['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'a']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]));
    }
}
