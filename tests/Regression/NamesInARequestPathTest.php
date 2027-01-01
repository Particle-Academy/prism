<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Batch\CancelBatchRequest;
use Prism\Prism\Batch\GetBatchResultsRequest;
use Prism\Prism\Batch\RetrieveBatchRequest;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Embeddings\Content;
use Prism\Prism\Embeddings\Request as EmbeddingsRequest;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Files\DeleteFileRequest;
use Prism\Prism\Files\DownloadFileRequest;
use Prism\Prism\Files\GetFileMetadataRequest;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Gemini\Handlers as Gemini;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Replicate\Concerns\HandlesPredictions;
use Prism\Prism\Providers\Vertex\Handlers as Vertex;
use Prism\Prism\Providers\Vertex\Vertex as VertexProvider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\RequestPath;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

/*
 * Some providers take a name or an id in the path of the request. One that
 * cannot be part of a path is refused before anything is sent.
 */

/** Values no path takes, whether it has one segment or several. */
const NAMES_REFUSED = [
    'empty' => '',
    'a url' => 'https://host.invalid/v1/x',
    'a url in capitals' => 'HTTP://host.invalid/x',
    'a url of another kind' => 'ftp://host.invalid/x',
    'a dot' => '.',
    'two dots' => '..',
    'two dots first' => '../x',
    'two dots inside' => 'models/../x',
    'two dots last' => 'models/..',
    'a dot inside' => 'models/./x',
    'a question mark' => 'x?a=b',
    'a number sign' => 'x#a',
    'a backslash' => 'models\x',
    'a space' => 'x y',
    'a space last' => 'x ',
    'a line break' => "x\n",
    'a tab' => "x\ty",
    'a null byte' => "x\0y",
    'a wide space' => "x\u{00A0}y",
    'a zero width space' => "x\u{200B}y",
    'an encoded slash' => 'models%2Fx',
    'an encoded slash in small letters' => 'models%2fx',
    'encoded dots' => '%2E%2e/x',
    'one encoded dot' => '.%2e/x',
    'a slash encoded twice' => 'models%252Fx',
    'not UTF-8' => "x\xFF",
];

const NAMES_KEPT = ['gemini-3-pro', 'models/x', 'tunedModels/x-1', 'publishers/google/models/x', 'x:latest', 'x@001', 'x_1.5-pro', 'x..y', '.x', 'example.com:x', 'x+y', 'é'];

const IDS_KEPT = ['file_011CNha8iCJcU1wXNR6q4V8w', 'batch_abc-123', 'file-abc', 'msgbatch_01.x', 'x:y'];

function namesProvider(string $name, array $config = []): Provider
{
    config()->set("prism.providers.{$name}.api_key", 'k');
    config()->set('prism.providers.vertex.project_id', 'p');
    config()->set('prism.providers.vertex.region', 'us-central1');
    config()->set('prism.providers.vertex.access_token', 't');
    config()->set('prism.providers.azure.url', 'https://azure.test');
    config()->set('prism.providers.azure.api_version', '2024-10-21');

    foreach ($config as $key => $value) {
        config()->set("prism.providers.{$name}.{$key}", $value);
    }

    return resolve(PrismManager::class)->resolve($name);
}

function namesSchema(): Schema
{
    return new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a']);
}

/** Every place that writes a name with one or more segments into the path. */
function namesSend(string $place, string $value): mixed
{
    [$provider, $way] = explode(' ', $place, 2);
    $name = $value;

    if ($way === 'text by its own deployment') {
        $way = 'text';
        $name = 'm';
        config()->set('prism.providers.azure.deployment_name', $value);
    }

    namesProvider($provider);

    return match ($way) {
        'text' => Prism::text()->using($provider, $name)->withPrompt('go')->asText(),
        'text with a kept prefix' => Prism::text()->using($provider, $name)->withPrompt('go')->withProviderOptions(['cachePrefix' => true])->asText(),
        'structured' => Prism::structured()->using($provider, $name)->withPrompt('go')->withSchema(namesSchema())->asStructured(),
        'stream' => iterator_to_array(Prism::text()->using($provider, $name)->withPrompt('go')->asStream(), false),
        'embeddings' => Prism::embeddings()->using($provider, $name)->fromInput('a')->asEmbeddings(),
        'several embeddings' => Prism::embeddings()->using($provider, $name)->fromInput('a')->fromInput('b')->asEmbeddings(),
        'image' => Prism::image()->using($provider, $name)->withPrompt('go')->generate(),
        'speech' => Prism::audio()->using($provider, $name)->withInput('go')->withVoice('v')->asAudio(),
    };
}

const NAMES_PLACES = [
    'gemini text' => ':generateContent', 'gemini text with a kept prefix' => ':generateContent', 'gemini structured' => ':generateContent', 'gemini stream' => ':streamGenerateContent?alt=sse', 'gemini embeddings' => ':embedContent', 'gemini several embeddings' => ':batchEmbedContents', 'gemini image' => ':predict', 'gemini speech' => ':generateContent',
    'vertex text' => ':generateContent', 'vertex structured' => ':generateContent', 'vertex stream' => ':streamGenerateContent?alt=sse', 'vertex embeddings' => ':predict',
    'azure text' => '/chat/completions', 'azure text by its own deployment' => '/chat/completions', 'azure structured' => '/chat/completions', 'azure stream' => '/chat/completions', 'azure embeddings' => '/embeddings', 'azure image' => '/images/generations',
];

/** Every place that writes an id, which is one segment, into the path. */
function namesSendId(string $place, string $id): mixed
{
    [$provider, $way] = explode(' ', $place, 2);

    return match ($way) {
        'voice' => [namesProvider($provider), Prism::audio()->using($provider, 'm')->withInput('go')->withVoice($id)->asAudio()],
        'project' => [namesProvider($provider, ['project_id' => $id]), Prism::text()->using($provider, 'm')->withPrompt('go')->asText()],
        'batch' => namesProvider($provider)->retrieveBatch(new RetrieveBatchRequest($id)),
        'batch results' => namesProvider($provider)->getBatchResults(new GetBatchResultsRequest($id)),
        'batch to cancel' => namesProvider($provider)->cancelBatch(new CancelBatchRequest($id)),
        'file' => namesProvider($provider)->getFileMetadata(new GetFileMetadataRequest($id)),
        'file to delete' => namesProvider($provider)->deleteFile(new DeleteFileRequest($id)),
        'file to download' => namesProvider($provider)->downloadFile(new DownloadFileRequest($id)),
    };
}

const IDS_PLACES = [
    'elevenlabs voice' => 'https://api.elevenlabs.io/v1/text-to-speech/{id}',
    'vertex project' => 'https://us-central1-aiplatform.googleapis.com/v1/projects/{id}/locations/us-central1/publishers/google/models/m:generateContent',
    'anthropic batch' => 'https://api.anthropic.com/v1/messages/batches/{id}',
    'anthropic batch results' => 'https://api.anthropic.com/v1/messages/batches/{id}/results',
    'anthropic batch to cancel' => 'https://api.anthropic.com/v1/messages/batches/{id}/cancel',
    'anthropic file' => 'https://api.anthropic.com/v1/files/{id}',
    'anthropic file to delete' => 'https://api.anthropic.com/v1/files/{id}',
    'anthropic file to download' => 'https://api.anthropic.com/v1/files/{id}/content',
    'openai batch' => 'https://api.openai.com/v1/batches/{id}',
    'openai batch results' => 'https://api.openai.com/v1/batches/{id}',
    'openai batch to cancel' => 'https://api.openai.com/v1/batches/{id}/cancel',
    'openai file' => 'https://api.openai.com/v1/files/{id}',
    'openai file to delete' => 'https://api.openai.com/v1/files/{id}',
    'openai file to download' => 'https://api.openai.com/v1/files/{id}/content',
];

function namesRefused(Closure $send, string $value): void
{
    Http::fake()->preventStrayRequests();
    $thrown = null;

    try {
        $send();
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(PrismException::class)
        ->and($thrown->getMessage())->toMatch('/^The [a-zA-Z ]+ cannot be part of a request path\.$/');
    Http::assertNothingSent();

    if (strlen($value) > 2) {
        expect($thrown->getMessage())->not->toContain($value);
    }
}

/** What the first request went to; the answer is of no interest here. */
function namesSentTo(Closure $send): array
{
    $sent = [];
    Http::fake(function (HttpRequest $request) use (&$sent) {
        $sent[] = $request->url();

        return Http::response([], 500);
    })->preventStrayRequests();

    try {
        $send();
    } catch (Throwable) {
        // Only the address is asked for.
    }

    return $sent;
}

it('refuses a name that cannot be part of a request path and sends nothing', function (string $place, string $value): void {
    // An Azure deployment that is not set gives way to the model.
    namesRefused(fn (): mixed => namesSend($place, $place === 'azure text by its own deployment' && $value === '' ? '.' : $value), $value);
})->with(array_keys(NAMES_PLACES))->with(NAMES_REFUSED);

it('refuses an id that is not one part of a request path and sends nothing', function (string $place, string $value): void {
    namesRefused(fn (): mixed => namesSendId($place, $value), $value);
})->with(array_keys(IDS_PLACES))->with([...NAMES_REFUSED, 'a slash' => 'x/y', 'a slash first' => '/x', 'a slash last' => 'x/']);

it('keeps a name that can be part of a request path', function (string $place, string $end, string $value): void {
    $base = match (strtok($place, ' ')) {
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/',
        'vertex' => 'https://us-central1-aiplatform.googleapis.com/v1/projects/p/locations/us-central1/publishers/google/models/',
        default => 'https://azure.test/openai/deployments/',
    };
    $end = $place === 'gemini image' && str_contains($value, 'gemini') ? ':generateContent' : $end;
    $sent = namesSentTo(fn (): mixed => namesSend($place, $value));

    expect(rawurldecode((string) preg_replace('/[?]api-version=.*$/', '', (string) end($sent))))->toBe($base.$value.$end);
})->with(array_map(fn (string $place, string $end): array => [$place, $end], array_keys(NAMES_PLACES), NAMES_PLACES))->with(NAMES_KEPT);

it('keeps an id that is one part of a request path', function (string $place, string $url, string $id): void {
    expect(namesSentTo(fn (): mixed => namesSendId($place, $id))[0] ?? null)->toBe(str_replace('{id}', $id, $url));
})->with(array_map(fn (string $place, string $url): array => [$place, $url], array_keys(IDS_PLACES), IDS_PLACES))->with(IDS_KEPT);

it('refuses such a name in a handler that is used on its own', function (string $handler, string $way): void {
    $value = '../x';
    $client = Http::baseUrl('https://own.invalid/models');
    $text = fn (): TextRequest => Prism::text()->using('gemini', $value)->withPrompt('go')->toRequest();
    $structured = fn (): StructuredRequest => Prism::structured()->using('gemini', $value)->withPrompt('go')->withSchema(namesSchema())->toRequest();

    $embeddings = fn (string ...$texts): EmbeddingsRequest => new EmbeddingsRequest($value, 'gemini', [], [], [], array_map(fn (string $text): Content => Content::make([$text]), $texts));

    namesRefused(fn (): mixed => match ("{$handler} {$way}") {
        'gemini text' => (new Gemini\Text($client, 'k'))->handle($text()),
        'gemini structured' => (new Gemini\Structured($client))->handle($structured()),
        'gemini stream' => iterator_to_array((new Gemini\Stream($client, 'k'))->handle($text()), false),
        'gemini embeddings' => (new Gemini\Embeddings($client))->handle($embeddings('a')),
        'gemini several embeddings' => (new Gemini\Embeddings($client))->handle($embeddings('a', 'b')),
        'gemini image' => (new Gemini\Images($client))->handle(Prism::image()->using('gemini', $value)->withPrompt('go')->toRequest()),
        'gemini speech' => (new Gemini\Audio($client))->handleTextToSpeech(Prism::audio()->using('gemini', $value)->withInput('go')->withVoice('v')->toTextToSpeechRequest()),
        'vertex text' => (new Vertex\Text($client, $value))->handle($text()),
        'vertex structured' => (new Vertex\Structured($client, $value))->handle($structured()),
        'vertex stream' => iterator_to_array((new Vertex\Stream($client, $value))->handle($text()), false),
        'vertex embeddings' => (new Vertex\Embeddings($client, $value))->handle($embeddings('a')),
    }, $value);
})->with([
    ['gemini', 'text'], ['gemini', 'structured'], ['gemini', 'stream'], ['gemini', 'embeddings'], ['gemini', 'several embeddings'], ['gemini', 'image'], ['gemini', 'speech'],
    ['vertex', 'text'], ['vertex', 'structured'], ['vertex', 'stream'], ['vertex', 'embeddings'],
]);

it('asks for no token when a Vertex name cannot be part of a request path', function (array $config, string $model, string $way): void {
    $asked = 0;
    $provider = new class($config['project_id'], 'us-central1', $asked) extends VertexProvider
    {
        public function __construct(string $project, string $region, public int &$asked)
        {
            parent::__construct($project, $region);
        }

        #[Override]
        protected function resolveAccessToken(): string
        {
            $this->asked++;

            return 't';
        }
    };

    $text = Prism::text()->using('vertex', $model)->withPrompt('go')->toRequest();

    namesRefused(fn (): mixed => match ($way) {
        'text' => $provider->text($text),
        'stream' => iterator_to_array($provider->stream($text), false),
        'structured' => $provider->structured(Prism::structured()->using('vertex', $model)->withPrompt('go')->withSchema(namesSchema())->toRequest()),
        'embeddings' => $provider->embeddings(new EmbeddingsRequest($model, 'vertex', [], [], [], [Content::make(['a'])])),
    }, '../x');
    expect($asked)->toBe(0);
})->with([[['project_id' => '../x'], 'm'], [['project_id' => 'p'], '../x']])->with(['text', 'stream', 'structured', 'embeddings']);

it('runs no approved tool when the name cannot be part of a request path', function (string $provider, string $way, string $model, int $runs): void {
    $ran = 0;
    $tool = Tool::as('note')->for('n')->withStringParameter('t', 't')->using(function (string $t) use (&$ran): string {
        $ran++;

        return 'ok';
    })->requiresApproval();
    $messages = [
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('c1', 'note', ['t' => 'a'])], [], [new ToolApprovalRequest('a1', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
        new ToolResultMessage([], [new ToolApprovalResponse('a1', true)]),
    ];
    namesProvider($provider);
    $pending = $way === 'structured' ? Prism::structured()->withSchema(namesSchema()) : Prism::text();
    $pending->using($provider, $model)->withTools([$tool])->withMaxSteps(3)->withMessages($messages);
    $send = fn (): mixed => match ($way) {
        'text' => $pending->asText(),
        'stream' => iterator_to_array($pending->asStream(), false),
        'structured' => $pending->asStructured(),
    };

    $runs === 0 ? namesRefused($send, $model) : expect(namesSentTo($send))->toHaveCount(1);
    expect($ran)->toBe($runs);
})->with([['gemini', 'text'], ['gemini', 'stream'], ['gemini', 'structured'], ['vertex', 'text'], ['vertex', 'stream'], ['vertex', 'structured'], ['azure', 'text'], ['azure', 'stream']])->with([['../x', 0], ['x', 1]]);

it('reads no picture when the name cannot be part of a request path', function (array $texts): void {
    $contents = array_map(fn (string $text): Content => Content::make([$text, Image::fromUrl('https://pictures.invalid/a.png')]), $texts);

    namesRefused(fn (): mixed => namesProvider('gemini')->embeddings(new EmbeddingsRequest('../x', 'gemini', [], [], [], $contents)), '../x');
})->with([[['a']], [['a', 'b']]]);

it('refuses the id of a Replicate run that cannot be part of a request path', function (string $id): void {
    config()->set('prism.providers.replicate.api_key', 'k');
    config()->set('prism.providers.replicate.use_sync_mode', false);
    config()->set('prism.providers.replicate.polling_interval', 0);
    Http::fake(['*' => Http::response(['id' => $id, 'status' => 'starting'])])->preventStrayRequests();

    expect(fn (): mixed => Prism::text()->using('replicate', 'a/b')->withPrompt('go')->asText())->toThrow(PrismException::class, 'The prediction id cannot be part of a request path.');
    Http::assertSentCount(1);
})->with(['../x', 'x/y', 'x?y', '']);

it('refuses to cancel a Replicate run by such an id', function (): void {
    $handler = new class
    {
        use HandlesPredictions;

        public function cancel(string $id): mixed
        {
            return $this->cancelPrediction(Http::baseUrl('https://own.invalid'), $id);
        }
    };

    namesRefused(fn (): mixed => $handler->cancel('../x'), '../x');
    expect(namesSentTo(fn (): mixed => $handler->cancel('abc')))->toBe(['https://own.invalid/predictions/abc/cancel']);
});

it('refuses the id of a result file that cannot be part of a request path', function (): void {
    Http::fake(['*' => Http::response(['id' => 'batch_1', 'status' => 'completed', 'output_file_id' => '../x'])])->preventStrayRequests();

    expect(fn (): mixed => namesProvider('openai')->getBatchResults(new GetBatchResultsRequest('batch_1')))->toThrow(PrismException::class, 'The file id cannot be part of a request path.');
    Http::assertSentCount(1);
});

it('leaves a model that is only part of the body as it is', function (): void {
    $sent = namesSentTo(fn (): mixed => [namesProvider('azure', ['api_version' => 'v1']), Prism::text()->using('azure', '../x y')->withPrompt('go')->asText()]);

    expect($sent)->toBe(['https://azure.test/openai/v1/chat/completions']);
});

it('refuses a name of slashes alone', function (string $place, string $value): void {
    namesRefused(fn (): mixed => namesSend($place, $value), $value);
})->with(['gemini text', 'vertex text', 'azure text'])->with(['/', '//', '///']);

it('keeps a name with a slash at its start or its end', function (string $value): void {
    expect(RequestPath::name($value, 'model name'))->toBe($value);
})->with(['/x', 'x/', 'a//x']);

it('tells names and ids apart', function (): void {
    expect(RequestPath::name('models/x', 'model name'))->toBe('models/x')
        ->and(RequestPath::segment('x', 'file id'))->toBe('x')
        ->and(fn (): string => RequestPath::segment('models/x', 'file id'))->toThrow(PrismException::class, 'The file id cannot be part of a request path.');
});
