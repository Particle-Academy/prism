<?php

declare(strict_types=1);

namespace Tests\Fixtures\ErrorTrace;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Batch\BatchJob;
use Prism\Prism\Batch\BatchListResult;
use Prism\Prism\Batch\BatchRequestItem;
use Prism\Prism\Batch\PendingRequest as PendingBatch;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Files\DeleteFileResult;
use Prism\Prism\Files\FileData;
use Prism\Prism\Files\FileListResult;
use Prism\Prism\Files\PendingRequest as PendingFiles;
use TypeError;

/** The calls for files and batches of each provider that has them, and the answers that end them with an error. */
final class FilesAndBatch
{
    /** Every request carries these. */
    public const HEADERS = [
        'openai' => [
            'Authorization' => 'Bearer '.Attempt::KEY,
            'OpenAI-Organization' => Attempt::ORGANIZATION,
            'OpenAI-Project' => Attempt::PROJECT,
            'X-Own' => Attempt::OWN_HEADER,
        ],
        'anthropic' => ['x-api-key' => Attempt::KEY, 'X-Own' => Attempt::OWN_HEADER],
    ];

    /** Answers that end every call with an error. */
    private const REFUSED = ['status 401', 'status 500', 'status 429', 'no connection', 'a redirect to another origin'];

    /** An answer of status 200 that says there was an error. */
    private const SAYS_ERROR = 'an error with status 200';

    /** An answer of status 200 that is no JSON. */
    private const NO_JSON = 'text with status 200';

    public static function configure(string $url = Attempt::URL): void
    {
        foreach (['openai', 'anthropic', 'groq'] as $provider) {
            config()->set("prism.providers.{$provider}.api_key", Attempt::KEY);
            config()->set("prism.providers.{$provider}.url", $url);
        }

        config()->set('prism.providers.openai.organization', Attempt::ORGANIZATION);
        config()->set('prism.providers.openai.project', Attempt::PROJECT);
    }

    /**
     * Every case of a provider's method: the call, the answers it gets, the
     * requests it sends, and the classes of the error and its previous errors.
     *
     * @return array<string, array{call: Closure(): mixed, answers: list<Closure>, requests: list<string>, errors: list<class-string>}>
     */
    public static function cases(string $provider, string $method): array
    {
        [$call, $requests, $answers] = self::calls($provider)[$method];
        $cases = [];

        foreach ($answers as $answer) {
            [$response, $errors] = self::answer($answer);
            $cases[$answer] = ['call' => $call, 'answers' => [$response], 'requests' => [$requests[0]], 'errors' => $errors];
        }

        // Where a call sends two requests, the second one fails too.
        if (isset($requests[1])) {
            foreach (['status 401', 'no connection'] as $answer) {
                [$response, $errors] = self::answer($answer);
                $cases["{$answer} for the second request"] = [
                    'call' => $call,
                    'answers' => [static fn () => Factory::response(['id' => 'made_1', 'status' => 'completed', 'output_file_id' => 'file_2']), $response],
                    'requests' => $requests,
                    'errors' => $errors,
                ];
            }
        }

        return $cases;
    }

    /** @return array{Closure, list<class-string>} an answer, and the classes of the error it ends a call with and of its previous errors */
    public static function answer(string $name): array
    {
        $error = ['type' => 'error', 'error' => ['type' => 'made_up', 'message' => 'no']];

        return match ($name) {
            'status 401' => [static fn () => Factory::response($error, 401), [PrismException::class, RequestException::class]],
            'status 500' => [static fn () => Factory::response($error, 500), [PrismException::class, RequestException::class]],
            'status 429' => [static fn () => Factory::response($error, 429), [PrismRateLimitedException::class, RequestException::class]],
            'no connection' => [static fn () => Factory::failedConnection('cURL error 7: Failed to connect'), [ConnectionException::class]],
            'a redirect to another origin' => [static fn () => Factory::response('', 302, ['Location' => 'https://elsewhere.test/']), [PrismUrlRefused::class]],
            self::SAYS_ERROR => [static fn () => Factory::response($error), [PrismException::class]],
            self::NO_JSON => [static fn () => Factory::response('no JSON'), [TypeError::class]],
        };
    }

    public static function files(string $provider): PendingFiles
    {
        return Prism::files()->using($provider)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]]);
    }

    public static function batch(string $provider): PendingBatch
    {
        return Prism::batch()->using($provider)->withClientOptions(['headers' => ['X-Own' => Attempt::OWN_HEADER]]);
    }

    /** @return list<string> */
    public static function methods(string $provider): array
    {
        return array_keys(self::calls($provider));
    }

    /** @return array<string, array{Closure(): mixed, list<string>, list<string>}> the call, its requests, and the answers that are errors to it */
    private static function calls(string $provider): array
    {
        $openAI = $provider === 'openai';
        $batches = $openAI ? 'batches' : 'messages/batches';
        // Text that is no JSON is no error to a list or a deletion.
        $listed = [...self::REFUSED, self::SAYS_ERROR];
        $mapped = [...$listed, self::NO_JSON];
        $items = static fn (): array => [new BatchRequestItem('a', Prism::text()->using($provider, 'm')->withPrompt(Attempt::PROMPT)->toRequest())];

        $calls = [
            'upload' => [static fn (): FileData => self::files($provider)->withProviderOptions(['purpose' => 'batch'])->upload(Attempt::FILE_CONTENT, 'a.txt', 'text/plain'), ['POST files'], $mapped],
            'list files' => [static fn (): FileListResult => self::files($provider)->list(5), ['GET files'], $listed],
            'getMetadata' => [static fn (): FileData => self::files($provider)->getMetadata('file_1'), ['GET files/file_1'], $mapped],
            'delete' => [static fn (): DeleteFileResult => self::files($provider)->delete('file_1'), ['DELETE files/file_1'], $listed],
            // The content of a file can be anything with status 200.
            'download' => [static fn (): string => self::files($provider)->download('file_1'), ['GET files/file_1/content'], self::REFUSED],
            'create' => [static fn (): BatchJob => self::batch($provider)->create($items()), $openAI ? ['POST files', 'POST batches'] : ['POST messages/batches'], $mapped],
            'retrieve' => [static fn (): BatchJob => self::batch($provider)->retrieve('batch_1'), ["GET {$batches}/batch_1"], $mapped],
            'list batches' => [static fn (): BatchListResult => self::batch($provider)->list(5), ["GET {$batches}"], $listed],
            'getResults' => [
                static fn (): array => self::batch($provider)->getResults('batch_1'),
                $openAI ? ['GET batches/batch_1', 'GET files/file_2/content'] : ['GET messages/batches/batch_1/results'],
                $openAI ? $mapped : self::REFUSED,
            ],
            'cancel' => [static fn (): BatchJob => self::batch($provider)->cancel('batch_1'), ["POST {$batches}/batch_1/cancel"], $mapped],
        ];

        if ($openAI) {
            $calls['create from a file'] = [static fn (): BatchJob => self::batch($provider)->create(inputFileId: 'file_1'), ['POST batches'], $mapped];
        }

        return $calls;
    }
}
