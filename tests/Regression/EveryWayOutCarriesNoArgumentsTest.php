<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Prism\Prism\Audio;
use Prism\Prism\Batch;
use Prism\Prism\Embeddings;
use Prism\Prism\Facades;
use Prism\Prism\Files;
use Prism\Prism\Fim;
use Prism\Prism\Http\Controllers\PrismChatController;
use Prism\Prism\Http\Controllers\PrismModelController;
use Prism\Prism\Images;
use Prism\Prism\Moderation;
use Prism\Prism\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\PrismServer;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\Adapters;
use Prism\Prism\Streaming\StreamCollector;
use Prism\Prism\Streaming\StreamedMessages;
use Prism\Prism\Structured;
use Prism\Prism\Text;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects;
use Prism\Prism\ValueObjects\Media;
use Prism\Prism\ValueObjects\Messages;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\ErrorTrace\Attempt;
use Tests\Fixtures\ErrorTrace\Seen;
use Tests\Fixtures\ErrorTrace\WaysOut;

// The rule of TraceArguments, tried: an error has no arguments in Prism's part of
// its stack trace, whoever threw it. Every public method of these classes stands
// here: with the cases that try it, or as one that only keeps or reads a value. A
// method that is in neither list fails the test.

/** The methods an error can leave, and what the names of their cases begin with. */
const WAYS_OUT = [
    Text\PendingRequest::class => [
        'generate' => 'text generate', 'asText' => 'text asText', 'asStream' => 'text asStream', 'toRequest' => 'text toRequest',
        'toolResultPairing' => 'text toolResultPairing', 'asDataStreamResponse' => 'asDataStreamResponse',
        'asEventStreamResponse' => 'asEventStreamResponse', 'asBroadcast' => 'asBroadcast',
        'withPrompt' => 'withPrompt', 'withSystemPrompt' => 'withSystemPrompt', 'withSystemPrompts' => 'withSystemPrompts',
        'withTools' => 'withTools', 'withToolChoice' => 'withToolChoice',
    ],
    Structured\PendingRequest::class => [
        'generate' => 'structured generate', 'asStructured' => 'structured asStructured', 'toRequest' => 'structured toRequest',
        'toolResultPairing' => 'structured toolResultPairing',
        'withPrompt' => 'withPrompt', 'withSystemPrompt' => 'withSystemPrompt', 'withSystemPrompts' => 'withSystemPrompts',
        'withTools' => 'withTools', 'withToolChoice' => 'withToolChoice',
    ],
    Embeddings\PendingRequest::class => [
        'generate' => 'embeddings generate', 'asEmbeddings' => 'embeddings asEmbeddings', 'fromArray' => 'fromArray', 'fromFile' => 'fromFile',
        'fromImages' => 'fromImages', 'fromAudios' => 'fromAudios', 'fromVideos' => 'fromVideos', 'fromDocuments' => 'fromDocuments',
        'fromContent' => 'fromContent', 'fromContents' => 'fromContents',
    ],
    Images\PendingRequest::class => [
        'generate' => 'images generate', 'toRequest' => 'toRequest of images',
        'withPrompt' => 'withPrompt', 'withSystemPrompt' => 'withSystemPrompt', 'withSystemPrompts' => 'withSystemPrompts',
    ],
    Audio\PendingRequest::class => [
        'asAudio' => 'audio asAudio', 'asText' => 'audio asText', 'asTextProviderId' => 'audio asTextProviderId', 'asTextAsync' => 'audio asTextAsync',
        'toTextToSpeechRequest' => 'toTextToSpeechRequest', 'toSpeechToTextRequest' => 'toSpeechToTextRequest',
    ],
    Moderation\PendingRequest::class => ['asModeration' => 'moderation asModeration', 'withInput' => 'withInput'],
    Fim\PendingRequest::class => ['asText' => 'fim asText', 'generate' => 'fim generate'],
    Files\PendingRequest::class => [
        'upload' => 'files upload', 'list' => 'files list', 'getMetadata' => 'files getMetadata', 'delete' => 'files delete', 'download' => 'files download',
    ],
    Batch\PendingRequest::class => [
        'create' => 'batch create', 'retrieve' => 'batch retrieve', 'list' => 'batch list', 'getResults' => 'batch getResults', 'cancel' => 'batch cancel',
    ],
    Adapters\BroadcastAdapter::class => ['__invoke' => 'asBroadcast'],
    Adapters\DataProtocolAdapter::class => ['__invoke' => 'asDataStreamResponse'],
    Adapters\SSEAdapter::class => ['__invoke' => 'asEventStreamResponse'],
    PrismChatController::class => ['__invoke' => 'server'],
    PrismManager::class => ['resolve' => 'resolve', 'extend' => 'extend'],
    Facades\Prism::class => ['provider' => 'provider'],
    Facades\Tool::class => ['__callStatic' => '__callStatic'],
    Tool::class => [
        'handle' => 'handle', 'needsApproval' => 'needsApproval', 'as' => 'as', 'assertNamed' => 'assertNamed', 'make' => 'make', 'withParameter' => 'withParameter',
        'parametersAsArray' => 'parametersAsArray', 'parametersAsObject' => 'parametersAsObject', 'parametersAsSchema' => 'parametersAsSchema',
        'providerOptions' => 'providerOptions of a tool',
    ],
    LaravelMcpTool::class => ['__construct' => '__construct', '__invoke' => '__invoke', 'eligibleForRegistration' => 'eligibleForRegistration'],
    Media\Media::class => [
        'fetchUrlContent' => 'fetchUrlContent', 'fetchPublicUrlContent' => 'fetchPublicUrlContent', 'fromPath' => 'fromPath', 'fromLocalPath' => 'fromLocalPath',
        'fromStoragePath' => 'fromStoragePath', 'rawContent' => 'rawContent', 'base64' => 'base64', 'withoutBytes' => 'withoutBytes', 'mimeType' => 'mimeType',
        'resource' => 'resource', 'toArray' => 'toArray', 'providerOptions' => 'providerOptions of media',
    ],
    Media\Document::class => [
        'fromPath' => 'fromPath of a document', 'fromLocalPath' => 'fromLocalPath of a document', 'fromStoragePath' => 'fromStoragePath of a document',
        'toArray' => 'toArray of a document',
    ],
    StreamCollector::class => ['collect' => 'collect'],
    StreamedMessages::class => ['fromEvents' => 'fromEvents'],
    Text\Request::class => [
        'messages' => 'messages of text', 'messagesBeforeResume' => 'messagesBeforeResume of text', 'storedMessages' => 'storedMessages of text',
        'allStoredMessages' => 'allStoredMessages of text', 'whileReadAsStored' => 'whileReadAsStored of text',
        'copyForAdmission' => 'copyForAdmission of text',
    ],
    Structured\Request::class => [
        'messages' => 'messages of structured', 'messagesBeforeResume' => 'messagesBeforeResume of structured', 'storedMessages' => 'storedMessages of structured',
        'allStoredMessages' => 'allStoredMessages of structured', 'whileReadAsStored' => 'whileReadAsStored of structured',
        'copyForAdmission' => 'copyForAdmission of structured',
    ],
    Text\Response::class => ['toArray' => 'toArray of a response'],
    Text\Step::class => ['toArray' => 'toArray of a step'],
    Structured\Response::class => ['toArray' => 'toArray of a structured response'],
    Structured\Step::class => ['toArray' => 'toArray of a structured step'],
    Moderation\Response::class => ['isFlagged' => 'isFlagged', 'firstFlagged' => 'firstFlagged', 'flagged' => 'flagged'],
    Messages\UserMessage::class => ['toArray' => 'toArray of a user message', 'providerOptions' => 'providerOptions of a message'],
    Messages\AssistantMessage::class => ['toArray' => 'toArray of an assistant message', 'providerOptions' => 'providerOptions of a message'],
    Messages\SystemMessage::class => ['providerOptions' => 'providerOptions of a message'],
    Messages\ToolResultMessage::class => ['toArray' => 'toArray of a message with results', 'providerOptions' => 'providerOptions of a message'],
    ToolResult::class => ['toArray' => 'toArray of a result'],
    ValueObjects\ModerationResult::class => ['fromArray' => 'fromArray of a moderation result'],
    ValueObjects\StreamFailureUsage::class => ['__construct' => '__construct of a failure usage'],
    ValueObjects\AdvertisedTool::class => ['from' => 'from of an advertised tool', 'digestOf' => 'digestOf'],
    ToolCall::class => [
        'arguments' => 'arguments', 'hasArguments' => 'hasArguments', 'argumentsAsObject' => 'argumentsAsObject', 'argumentsAsJson' => 'argumentsAsJson',
        '__construct' => '__construct of a call', 'argumentsFailure' => 'argumentsFailure', 'storableArguments' => 'storableArguments', 'hasMalformedArguments' => 'hasMalformedArguments',
        'argumentsForResult' => 'argumentsForResult', 'withoutMalformedArguments' => 'withoutMalformedArguments',
        'replayableArgumentsText' => 'replayableArgumentsText', 'toArray' => 'toArray of a call',
    ],
];

/** What a built request has from a trait. */
const WAYS_OUT_OF_A_BUILT_REQUEST = ['providerOptions' => 'providerOptions of a built request'];

/** Every request has these, from a trait. */
const WAYS_OUT_OF_EVERY_REQUEST = [
    'using' => 'using', 'usingProviderConfig' => 'usingProviderConfig', 'whenProvider' => 'whenProvider', 'providerOptions' => 'providerOptions',
];

/** What a provider has for the app itself. The rest of its methods are called by the requests above. */
const WAYS_OUT_OF_A_PROVIDER = ['listModels' => 'listModels', 'projectPayload' => 'projectPayload', 'cache' => 'cache', 'ocr' => 'ocr'];

/**
 * Methods that only keep or read a value: they throw no error of their own and call nothing of the app. What is left are
 * errors raised before the method starts, which can still hold the values of that call: a value is missing or has the wrong type, an object
 * cannot be turned into text, or the method does not exist.
 */
const NO_WAY_OUT = [
    Text\PendingRequest::class => [
        'withStepAdmission', 'withClientOptions', 'withClientRetry', 'withMaxSteps', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK',
        'withMessages', 'withThread', 'withProviderOptions',
        'withProviderTools', 'withReasoning', 'reasoningEnabled', 'withTelemetryMetadata', 'tools', 'withoutToolErrorHandling',
    ],
    Structured\PendingRequest::class => [
        'withStepAdmission', 'withClientOptions', 'withClientRetry', 'withMaxSteps', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK',
        'usingStructuredMode', 'withMessages', 'withThread', 'withProviderOptions',
        'withProviderTools', 'withReasoning', 'reasoningEnabled', 'withSchema', 'withTelemetryMetadata', 'tools', 'withoutToolErrorHandling',
    ],
    Embeddings\PendingRequest::class => [
        'fromInput', 'fromImage', 'fromAudio', 'fromVideo', 'fromDocument',
        'withClientOptions', 'withClientRetry', 'withProviderOptions', 'withTelemetryMetadata',
    ],
    Images\PendingRequest::class => [
        'withClientOptions', 'withClientRetry', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK',
        'withProviderOptions', 'withTelemetryMetadata',
    ],
    Audio\PendingRequest::class => [
        'withInput', 'withVoice', 'withClientOptions', 'withClientRetry', 'withMaxTokens', 'usingTemperature',
        'usingTopP', 'usingTopK', 'withProviderOptions',
    ],
    Moderation\PendingRequest::class => ['withClientOptions', 'withClientRetry', 'withProviderOptions'],
    Fim\PendingRequest::class => [
        'withPrompt', 'withSuffix', 'withMaxTokens', 'withTemperature', 'withTopP', 'withStop', 'toRequest', 'withClientOptions', 'withClientRetry',
        'usingTemperature', 'usingTopP', 'usingTopK', 'withProviderOptions',
    ],
    Files\PendingRequest::class => [
        'toUploadRequest', 'toListRequest', 'toGetMetadataRequest', 'toDeleteRequest', 'toDownloadRequest', 'withClientOptions', 'withClientRetry',
        'withProviderOptions',
    ],
    Batch\PendingRequest::class => [
        'toCreateRequest', 'toRetrieveRequest', 'toListRequest', 'toGetResultsRequest', 'toCancelRequest', 'withClientOptions', 'withClientRetry',
        'withProviderOptions',
    ],
    PrismModelController::class => ['__invoke'],
    PrismServer::class => ['renderErrorsUsing', 'errorRenderer', 'register', 'prisms'],
    Prism::class => [
        'classifyToolResultsUsing', 'handleToolErrorsUsing', 'text', 'structured', 'embeddings', 'image', 'audio', 'moderation', 'files', 'batch', 'fim',
    ],
    Facades\Prism::class => ['fake'],
    Tool::class => [
        'for', 'using', 'clientExecuted', 'isClientExecuted', 'withholdOtherCalls', 'withholdsOtherCalls', 'requiresApproval', 'hasApprovalConfigured',
        'namesParameter', 'failed', 'withoutErrorHandling', 'withErrorHandling', 'concurrent', 'isConcurrent', 'withStringParameter',
        'withNumberParameter', 'withBooleanParameter', 'withArrayParameter', 'withObjectParameter', 'withEnumParameter', 'requiredParameters', 'parameters',
        'name', 'description', 'hasParameters', 'failedHandler',
        'copyWithProviderOptions', 'withProviderOptions',
    ],
    Media\Media::class => [
        'fromFileId', 'fromUrl', 'fromRawContent', 'fromBase64', 'as', 'filename', 'isFileId', 'isFile', 'isUrl',
        'hasBase64', 'hasMimeType', 'hasRawContent', 'hasUrl', 'fileId', 'localPath', 'storagePath', 'url',
        'useTestSeams', 'copyWithProviderOptions', 'withProviderOptions',
    ],
    Media\Document::class => [
        'fromFileId', 'fromUrl', 'fromRawContent', 'fromBase64', 'fromText', 'fromChunks', 'isChunks',
        'setDocumentTitle', 'documentTitle', 'chunks',
    ],
    ToolCall::class => ['appendArgumentFragment', 'fromStreamedArguments'],
    Text\Request::class => [
        'toolChoice', 'tools', 'topP', 'topK', 'providerTools', 'temperature', 'maxTokens', 'maxSteps', 'requireEveryResultToPair', 'withWaitingCall', 'everyResultPairs',
        'replaceLastMessage', 'toolResultPairing', 'callIdsPerResponse', 'pairsToolResultsBy', 'prompt', 'systemPrompts', 'addMessage', 'endsWithAddedMessage',
        'setMessages', 'setMessagesAndStored', 'resetToolChoice', 'isSentBy', 'sentBy', 'admitsStepsWith', 'stepAdmission', 'nextStepIndex', 'withReasoning', 'reasoningEnabled',
    ],
    Structured\Request::class => [
        'schema', 'mode',
        'toolChoice', 'tools', 'topP', 'topK', 'providerTools', 'temperature', 'maxTokens', 'maxSteps', 'requireEveryResultToPair', 'withWaitingCall', 'everyResultPairs',
        'replaceLastMessage', 'toolResultPairing', 'callIdsPerResponse', 'pairsToolResultsBy', 'prompt', 'systemPrompts', 'addMessage', 'endsWithAddedMessage',
        'setMessages', 'setMessagesAndStored', 'resetToolChoice', 'isSentBy', 'sentBy', 'admitsStepsWith', 'stepAdmission', 'nextStepIndex', 'withReasoning', 'reasoningEnabled',
    ],
    Embeddings\Request::class => ['inputs', 'images', 'contents', 'hasImages', 'hasContents', 'hasInputs'],
    Images\Request::class => ['prompt', 'systemPrompts', 'additionalContent'],
    Moderation\Request::class => ['inputs'],
    Fim\Request::class => ['prompt', 'suffix', 'maxTokens', 'temperature', 'topP', 'stop'],
    Audio\SpeechToTextRequest::class => ['input'],
    Audio\SpeechToTextAsyncRequest::class => ['input'],
    Audio\TextToSpeechRequest::class => ['input', 'voice'],
    ToolApprovalResponse::class => ['reasonForModel', 'toArray'],
    ValueObjects\ToolApprovalRequest::class => ['fromArray', 'argumentsAreAsSent', 'toArray'],
    ValueObjects\AdvertisedTool::class => ['toArray'],
    ValueObjects\Artifact::class => ['fromRawContent', 'rawContent', 'toArray'],
    ValueObjects\Embedding::class => ['fromArray', 'toArray'],
    ValueObjects\EmbeddingsUsage::class => ['toArray'],
    ValueObjects\GeneratedAudio::class => ['toArray'],
    ValueObjects\GeneratedImage::class => ['hasRevisedPrompt', 'toArray'],
    ValueObjects\Meta::class => ['toArray'],
    ValueObjects\ModerationResult::class => ['toArray'],
    ValueObjects\ProviderRateLimit::class => ['toArray'],
    ValueObjects\ProviderTool::class => ['optionsAsObject'],
    ValueObjects\ProviderToolCall::class => ['toArray'],
    ValueObjects\StepRejection::class => ['withResults', 'resultFor'],
    ValueObjects\StreamFailureUsage::class => ['toArray', 'jsonSerialize'],
    ValueObjects\ToolOutput::class => ['hasArtifacts'],
    ValueObjects\Usage::class => ['toArray'],
    Moderation\Response::class => ['toArray'],
    Images\Response::class => ['firstImage', 'hasImages', 'imageCount', 'toArray'],
    Messages\UserMessage::class => ['text', 'images', 'media', 'documents', 'audios', 'videos', 'copyWithProviderOptions', 'withProviderOptions', 'withCacheHint', 'cacheStability', 'cacheTtl'],
    Messages\AssistantMessage::class => ['withToolCalls', 'copyWithProviderOptions', 'withProviderOptions', 'withCacheHint', 'cacheStability', 'cacheTtl'],
    Messages\SystemMessage::class => ['toArray', 'copyWithProviderOptions', 'withProviderOptions', 'withCacheHint', 'cacheStability', 'cacheTtl'],
    Messages\ToolResultMessage::class => ['findByApprovalId', 'copyWithProviderOptions', 'withProviderOptions', 'withCacheHint', 'cacheStability', 'cacheTtl'],
    ToolResult::class => ['hasArtifacts'],
    Embeddings\Response::class => ['toArray'],
    Fim\Response::class => ['toArray'],
    Audio\AudioResponse::class => ['toArray'],
    Audio\TextResponse::class => ['toArray'],
];

const NO_WAY_OUT_OF_EVERY_REQUEST = ['provider', 'model', 'providerKey'];

/** What the built requests have in common, from traits or by habit: they keep a setting or read one. */
const NO_WAY_OUT_OF_A_BUILT_REQUEST = [
    'is', 'model', 'provider', 'clientOptions', 'clientRetry', 'withClientOptions', 'withClientRetry', 'withProviderOptions',
];

/** Of the constructors, these throw an error or run code of the app. The others only keep their values. */
const CONSTRUCTORS = [LaravelMcpTool::class, ToolCall::class, ValueObjects\StreamFailureUsage::class];

/** The methods of a provider that the requests above call, and its own that only read a value. */
const CALLED_BY_THE_REQUESTS = [
    'text', 'structured', 'embeddings', 'images', 'moderation', 'textToSpeech', 'speechToText', 'speechToTextProviderId', 'speechToTextAsync', 'fim', 'stream',
    'batch', 'retrieveBatch', 'listBatches', 'getBatchResults', 'cancelBatch', 'uploadFile', 'listFiles', 'getFileMetadata', 'deleteFile', 'downloadFile',
    'markRequestFormat', 'handleRequestException', 'projectedPayloadFormat', 'betaFeaturesFor',
    'usesV1ForModel', 'resolveModelIdentifier',
];

/** @return list<string> the public methods Prism's code gives a class, with its constructor when that can fail by itself */
function waysOutMethods(string $class): array
{
    $source = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;
    $methods = array_filter(
        (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
        static fn (ReflectionMethod $method): bool => $method->class === $class && (! $method->isConstructor() || in_array($class, CONSTRUCTORS, true)) && str_starts_with((string) $method->getFileName(), $source),
    );

    return array_values(array_map(static fn (ReflectionMethod $method): string => $method->name, $methods));
}

/** @return list<class-string> the classes of the files of a pattern in src */
function waysOutClasses(string $pattern): array
{
    $source = dirname(__DIR__, 2).'/src/';

    return array_map(
        static fn (string $file): string => 'Prism\Prism\\'.strtr(substr($file, strlen($source), -4), '/', '\\'),
        glob($source.$pattern),
    );
}

beforeEach(function (): void {
    $this->ignoresArguments = ini_set('zend.exception_ignore_args', '0');
    WaysOut::configure();
    app(ExceptionHandler::class)->reportable(static function (Throwable $error): bool {
        Seen::see('reported', $error);

        return false;
    });
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoresArguments);
});

test('an error has no arguments of Prism', function (string $case): void {
    [$call, $answers, $expected] = WaysOut::cases()[$case];

    [$errors, $faults] = Seen::during($call, $answers);

    expect($faults)->toBe([])
        ->and($errors)->toBe($expected);
})->with(fn (): array => array_keys(WaysOut::cases()));

test('a provider config that stands in the place of another value is not in the error', function (Closure $call): void {
    $attempt = Attempt::of($call, []);

    expect($attempt->error)->toBeInstanceOf(TypeError::class)
        ->and($attempt->cameThroughPrism())->toBeTrue()
        ->and($attempt->holdsValue())->toBeFalse();
})->with([
    'using without a model' => [static fn () => Facades\Prism::text()->using('openai', ['api_key' => Attempt::KEY])],
    'using without a provider' => [static fn () => Facades\Prism::text()->using(['api_key' => Attempt::KEY], 'm')],
    'provider without a name' => [static fn (): Provider => Facades\Prism::provider(['api_key' => Attempt::KEY])],
    'resolve without a name' => [static fn () => app(PrismManager::class)->resolve(['api_key' => Attempt::KEY])],
    'usingProviderConfig with the key alone' => [static fn () => Facades\Prism::text()->using('openai', 'm')->usingProviderConfig(Attempt::KEY)],
]);

test('every public method is tried, or only keeps or reads a value', function (): void {
    $requests = waysOutClasses('*/PendingRequest.php');
    $built = array_filter(waysOutClasses('*/*Request.php'), static fn (string $class): bool => str_ends_with($class, 'Request')
        && ! str_ends_with($class, 'PendingRequest') && is_a($class, Throwable::class, true) === false && ! interface_exists($class)
        && ! str_starts_with($class, 'Prism\Prism\ValueObjects'));
    $classes = array_unique([
        ...$requests,
        ...$built,
        ...waysOutClasses('Streaming/Adapters/*.php'),
        ...waysOutClasses('Http/Controllers/*.php'),
        ...waysOutClasses('Tools/*.php'),
        ...waysOutClasses('Prism*.php'),
        ...array_filter(waysOutClasses('ValueObjects/Media/*.php'), static fn (string $class): bool => is_a($class, Media\Media::class, true)),
        ...waysOutClasses('*/*Response.php'),
        ...waysOutClasses('*/Step.php'),
        ...waysOutClasses('ValueObjects/Messages/*.php'),
        ...waysOutClasses('Facades/*.php'),
        ...array_filter(waysOutClasses('ValueObjects/*.php'), static fn (string $class): bool => ! enum_exists($class)),
        Tool::class, StreamCollector::class, StreamedMessages::class,
    ]);
    $new = $gone = [];

    foreach ($classes as $class) {
        $isRequest = in_array($class, $requests, true);
        $known = [
            ...array_keys(WAYS_OUT[$class] ?? []), ...NO_WAY_OUT[$class] ?? [],
            ...$isRequest ? [...array_keys(WAYS_OUT_OF_EVERY_REQUEST), ...NO_WAY_OUT_OF_EVERY_REQUEST] : [],
            ...in_array($class, $built, true) ? array_intersect([...NO_WAY_OUT_OF_A_BUILT_REQUEST, ...array_keys(WAYS_OUT_OF_A_BUILT_REQUEST)], waysOutMethods($class)) : [],
            ...str_ends_with($class, 'ServiceProvider') ? ['boot', 'register'] : [],
        ];
        $new[$class] = array_values(array_diff(waysOutMethods($class), $known));
        $gone[$class] = array_values(array_diff($known, waysOutMethods($class)));
    }

    expect($requests)->toHaveCount(9)
        ->and(count($built))->toBeGreaterThanOrEqual(19)
        ->and(array_filter($new))->toBe([])
        ->and(array_filter($gone))->toBe([])
        ->and(array_diff([...array_keys(WAYS_OUT), ...array_keys(NO_WAY_OUT)], $classes))->toBe([]);
});

test('every public method of a provider is tried, or is called by a request', function (): void {
    $providers = array_filter(waysOutClasses('Providers/*/*.php'), static fn (string $class): bool => is_a($class, Provider::class, true));
    $new = [];

    foreach ([Provider::class, ...$providers] as $class) {
        $new[$class] = array_values(array_diff(waysOutMethods($class), array_keys(WAYS_OUT_OF_A_PROVIDER), CALLED_BY_THE_REQUESTS));
    }

    expect(count($providers))->toBeGreaterThanOrEqual(18)
        ->and(array_filter($new))->toBe([]);
});

test('every way out has its cases', function (): void {
    $cases = array_keys(WaysOut::cases());
    $without = [];

    foreach ([...array_values(WAYS_OUT), WAYS_OUT_OF_EVERY_REQUEST, WAYS_OUT_OF_A_BUILT_REQUEST, WAYS_OUT_OF_A_PROVIDER] as $methods) {
        foreach ($methods as $name) {
            if (preg_grep('/^'.preg_quote($name, '/').'(:| of )/', $cases) === []) {
                $without[] = $name;
            }
        }
    }

    expect($without)->toBe([]);
});

test('every provider with a list of models is tried', function (): void {
    $providers = array_filter(
        waysOutClasses('Providers/*/*.php'),
        static fn (string $class): bool => is_a($class, Provider::class, true) && (new ReflectionMethod($class, 'listModels'))->class === $class,
    );

    expect(array_values(array_map(static fn (string $class): string => strtolower(class_basename($class)), $providers)))
        ->toEqualCanonicalizing(WaysOut::LISTS_MODELS);
});

test('Prism reports no error, and gives none to an event, without taking the arguments out', function (): void {
    $given = 0;
    $bare = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach (file((string) $file) as $line) {
            if (preg_match('/(?<![\w>:$])report\(|new GenerationFailed\(/', $line) === 1 && ! str_starts_with(trim($line), '*')) {
                $given++;

                if (! str_contains($line, 'TraceArguments::remove($')) {
                    $bare[] = trim($line);
                }
            }
        }
    }

    expect($bare)->toBe([])->and($given)->toBe(7);
});
