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
use Prism\Prism\Structured;
use Prism\Prism\Text;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\Media;
use Tests\Fixtures\ErrorTrace\Seen;
use Tests\Fixtures\ErrorTrace\WaysOut;

// An error has no arguments in Prism's part of its stack trace when it leaves a
// public call of Prism, when Prism reports it, and when Prism gives it to the
// app, whoever threw it. Every public method of these classes stands here: with
// the cases that try it, or as one that sends nothing and runs no code of the
// app. A method that is in neither list fails the test.

/** The methods an error can leave, and what the names of their cases begin with. */
const WAYS_OUT = [
    Text\PendingRequest::class => [
        'generate' => 'text generate', 'asText' => 'text asText', 'asStream' => 'text asStream', 'toRequest' => 'text toRequest',
        'toolResultPairing' => 'text toolResultPairing', 'asDataStreamResponse' => 'asDataStreamResponse',
        'asEventStreamResponse' => 'asEventStreamResponse', 'asBroadcast' => 'asBroadcast',
    ],
    Structured\PendingRequest::class => [
        'generate' => 'structured generate', 'asStructured' => 'structured asStructured', 'toRequest' => 'structured toRequest',
        'toolResultPairing' => 'structured toolResultPairing',
    ],
    Embeddings\PendingRequest::class => ['generate' => 'embeddings generate', 'asEmbeddings' => 'embeddings asEmbeddings'],
    Images\PendingRequest::class => ['generate' => 'images generate'],
    Audio\PendingRequest::class => [
        'asAudio' => 'audio asAudio', 'asText' => 'audio asText', 'asTextProviderId' => 'audio asTextProviderId', 'asTextAsync' => 'audio asTextAsync',
    ],
    Moderation\PendingRequest::class => ['asModeration' => 'moderation asModeration'],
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
    PrismManager::class => ['resolve' => 'resolve'],
    Facades\Prism::class => ['provider' => 'provider'],
    Tool::class => ['handle' => 'handle', 'needsApproval' => 'needsApproval'],
    LaravelMcpTool::class => ['__invoke' => '__invoke'],
    Media\Media::class => ['fetchUrlContent' => 'fetchUrlContent', 'fetchPublicUrlContent' => 'fetchPublicUrlContent'],
];

/** Every request has these two, from a trait. */
const WAYS_OUT_OF_EVERY_REQUEST = ['using' => 'using', 'usingProviderConfig' => 'usingProviderConfig', 'whenProvider' => 'whenProvider'];

/** What a provider has for the app itself. The rest of its methods are called by the requests above. */
const WAYS_OUT_OF_A_PROVIDER = ['listModels' => 'listModels', 'projectPayload' => 'projectPayload', 'cache' => 'cache', 'ocr' => 'ocr'];

/** Methods that send nothing and run no code of the app: they keep a setting, build a value or read one. */
const NO_WAY_OUT = [
    Text\PendingRequest::class => [
        'withStepAdmission', 'withClientOptions', 'withClientRetry', 'withMaxSteps', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK',
        'withToolChoice', 'withMessages', 'withThread', 'withPrompt', 'withSystemPrompt', 'withSystemPrompts', 'withProviderOptions', 'providerOptions',
        'withProviderTools', 'withReasoning', 'reasoningEnabled', 'withTelemetryMetadata', 'withTools', 'tools', 'withoutToolErrorHandling',
    ],
    Structured\PendingRequest::class => [
        'withStepAdmission', 'withClientOptions', 'withClientRetry', 'withMaxSteps', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK',
        'usingStructuredMode', 'withToolChoice', 'withMessages', 'withThread', 'withPrompt', 'withSystemPrompt', 'withSystemPrompts', 'withProviderOptions',
        'providerOptions', 'withProviderTools', 'withReasoning', 'reasoningEnabled', 'withSchema', 'withTelemetryMetadata', 'withTools', 'tools', 'withoutToolErrorHandling',
    ],
    Embeddings\PendingRequest::class => [
        'fromInput', 'fromArray', 'fromFile', 'fromImage', 'fromImages', 'fromAudio', 'fromAudios', 'fromVideo', 'fromVideos', 'fromDocument', 'fromDocuments',
        'fromContent', 'fromContents', 'withClientOptions', 'withClientRetry', 'withProviderOptions', 'providerOptions', 'withTelemetryMetadata',
    ],
    Images\PendingRequest::class => [
        'toRequest', 'withClientOptions', 'withClientRetry', 'withMaxTokens', 'usingTemperature', 'usingTopP', 'usingTopK', 'withPrompt', 'withSystemPrompt',
        'withSystemPrompts', 'withProviderOptions', 'providerOptions', 'withTelemetryMetadata',
    ],
    Audio\PendingRequest::class => [
        'withInput', 'withVoice', 'toTextToSpeechRequest', 'toSpeechToTextRequest', 'withClientOptions', 'withClientRetry', 'withMaxTokens', 'usingTemperature',
        'usingTopP', 'usingTopK', 'withProviderOptions', 'providerOptions',
    ],
    Moderation\PendingRequest::class => ['withInput', 'withClientOptions', 'withClientRetry', 'withProviderOptions', 'providerOptions'],
    Fim\PendingRequest::class => [
        'withPrompt', 'withSuffix', 'withMaxTokens', 'withTemperature', 'withTopP', 'withStop', 'toRequest', 'withClientOptions', 'withClientRetry',
        'usingTemperature', 'usingTopP', 'usingTopK', 'withProviderOptions', 'providerOptions',
    ],
    Files\PendingRequest::class => [
        'toUploadRequest', 'toListRequest', 'toGetMetadataRequest', 'toDeleteRequest', 'toDownloadRequest', 'withClientOptions', 'withClientRetry',
        'withProviderOptions', 'providerOptions',
    ],
    Batch\PendingRequest::class => [
        'toCreateRequest', 'toRetrieveRequest', 'toListRequest', 'toGetResultsRequest', 'toCancelRequest', 'withClientOptions', 'withClientRetry',
        'withProviderOptions', 'providerOptions',
    ],
    PrismModelController::class => ['__invoke'],
    PrismManager::class => ['extend'],
    PrismServer::class => ['renderErrorsUsing', 'errorRenderer', 'register', 'prisms'],
    Prism::class => [
        'classifyToolResultsUsing', 'handleToolErrorsUsing', 'text', 'structured', 'embeddings', 'image', 'audio', 'moderation', 'files', 'batch', 'fim',
    ],
    Facades\Prism::class => ['fake'],
    Tool::class => [
        'as', 'for', 'using', 'clientExecuted', 'isClientExecuted', 'withholdOtherCalls', 'withholdsOtherCalls', 'requiresApproval', 'hasApprovalConfigured',
        'namesParameter', 'make', 'failed', 'withoutErrorHandling', 'withErrorHandling', 'concurrent', 'isConcurrent', 'withParameter', 'withStringParameter',
        'withNumberParameter', 'withBooleanParameter', 'withArrayParameter', 'withObjectParameter', 'withEnumParameter', 'requiredParameters', 'parameters',
        'parametersAsArray', 'parametersAsObject', 'parametersAsSchema', 'name', 'assertNamed', 'description', 'hasParameters', 'failedHandler',
        'copyWithProviderOptions', 'withProviderOptions', 'providerOptions',
    ],
    LaravelMcpTool::class => ['eligibleForRegistration'],
    Media\Media::class => [
        'fromFileId', 'fromPath', 'fromLocalPath', 'fromStoragePath', 'fromUrl', 'fromRawContent', 'fromBase64', 'as', 'filename', 'isFileId', 'isFile', 'isUrl',
        'hasBase64', 'hasMimeType', 'hasRawContent', 'hasUrl', 'fileId', 'localPath', 'storagePath', 'url', 'rawContent', 'base64', 'withoutBytes', 'mimeType',
        'resource', 'toArray', 'useTestSeams', 'copyWithProviderOptions', 'withProviderOptions', 'providerOptions',
    ],
    Media\Document::class => [
        'fromFileId', 'fromPath', 'fromLocalPath', 'fromStoragePath', 'fromUrl', 'fromRawContent', 'fromBase64', 'fromText', 'fromChunks', 'isChunks',
        'setDocumentTitle', 'documentTitle', 'chunks', 'toArray',
    ],
];

const NO_WAY_OUT_OF_EVERY_REQUEST = ['provider', 'model', 'providerKey'];

/** The methods of a provider that the requests above call, and its own that send nothing. */
const CALLED_BY_THE_REQUESTS = [
    'text', 'structured', 'embeddings', 'images', 'moderation', 'textToSpeech', 'speechToText', 'speechToTextProviderId', 'speechToTextAsync', 'fim', 'stream',
    'batch', 'retrieveBatch', 'listBatches', 'getBatchResults', 'cancelBatch', 'uploadFile', 'listFiles', 'getFileMetadata', 'deleteFile', 'downloadFile',
    'markRequestFormat', 'handleRequestException', 'projectedPayloadFormat', 'betaFeaturesFor',
    'usesV1ForModel', 'resolveModelIdentifier',
];

/** @return list<string> the public methods Prism's code gives a class, without its constructor */
function waysOutMethods(string $class): array
{
    $source = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;
    $methods = array_filter(
        (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
        static fn (ReflectionMethod $method): bool => $method->class === $class && ! $method->isConstructor() && str_starts_with((string) $method->getFileName(), $source),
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

test('every public method is tried, or sends nothing and runs no code of the app', function (): void {
    $requests = waysOutClasses('*/PendingRequest.php');
    $classes = array_unique([
        ...$requests,
        ...waysOutClasses('Streaming/Adapters/*.php'),
        ...waysOutClasses('Http/Controllers/*.php'),
        ...waysOutClasses('Tools/*.php'),
        ...waysOutClasses('Prism*.php'),
        ...array_filter(waysOutClasses('ValueObjects/Media/*.php'), static fn (string $class): bool => is_a($class, Media\Media::class, true)),
        Tool::class, Facades\Prism::class,
    ]);
    $new = $gone = [];

    foreach ($classes as $class) {
        $isRequest = in_array($class, $requests, true);
        $known = [
            ...array_keys(WAYS_OUT[$class] ?? []), ...NO_WAY_OUT[$class] ?? [],
            ...$isRequest ? [...array_keys(WAYS_OUT_OF_EVERY_REQUEST), ...NO_WAY_OUT_OF_EVERY_REQUEST] : [],
            ...str_ends_with($class, 'ServiceProvider') ? ['boot', 'register'] : [],
        ];
        $new[$class] = array_values(array_diff(waysOutMethods($class), $known));
        $gone[$class] = array_values(array_diff($known, waysOutMethods($class)));
    }

    expect($requests)->toHaveCount(9)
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

    foreach ([...array_values(WAYS_OUT), WAYS_OUT_OF_EVERY_REQUEST, WAYS_OUT_OF_A_PROVIDER] as $methods) {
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
