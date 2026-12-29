<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRequestTooLargeException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Mistral\Mistral;

beforeEach(function (): void {
    $this->provider = new Mistral(
        apiKey: 'test-key',
        url: 'https://api.mistral.ai/v1'
    );
});

function createMistralMockResponse(int $statusCode, array $json = [], array $headers = []): Response
{
    $mockResponse = Mockery::mock(Response::class);
    $mockResponse->shouldReceive('getStatusCode')->andReturn($statusCode);
    $mockResponse->shouldReceive('status')->andReturn($statusCode);
    $mockResponse->shouldReceive('json')->andReturn($json);
    $mockResponse->shouldReceive('toPsrResponse')->andReturn(new PsrResponse($statusCode));
    $mockResponse->shouldReceive('getHeaders')->andReturn($headers);
    $mockResponse->shouldReceive('header')->with('ratelimitbysize-limit')->andReturn($headers['ratelimitbysize-limit'] ?? '0');
    $mockResponse->shouldReceive('header')->with('ratelimitbysize-remaining')->andReturn($headers['ratelimitbysize-remaining'] ?? '0');
    $mockResponse->shouldReceive('header')->with('ratelimitbysize-reset')->andReturn($headers['ratelimitbysize-reset'] ?? '0');

    return $mockResponse;
}

it('handles rate limit errors (429)', function (): void {
    $mockResponse = createMistralMockResponse(429, [
        'object' => 'error',
        'message' => 'Rate limit exceeded',
        'type' => 'rate_limit_error',
    ]);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismRateLimitedException::class);
});

it('handles provider overloaded errors (503)', function (): void {
    $mockResponse = createMistralMockResponse(503, []);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismProviderOverloadedException::class);
});

it('handles provider overloaded errors (529)', function (): void {
    $mockResponse = createMistralMockResponse(529, []);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismProviderOverloadedException::class);
});

it('handles request too large errors (413)', function (): void {
    $mockResponse = createMistralMockResponse(413, []);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismRequestTooLargeException::class);
});

it('handles errors with type and message', function (): void {
    $mockResponse = createMistralMockResponse(400, [
        'object' => 'error',
        'type' => 'invalid_request_error',
        'message' => 'Invalid model specified',
    ]);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismException::class, 'Mistral Error [400]: invalid_request_error - Invalid model specified');
});

it('handles errors with object fallback for type', function (): void {
    $mockResponse = createMistralMockResponse(400, [
        'object' => 'error',
        'message' => 'Invalid model specified',
    ]);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismException::class, 'Mistral Error [400]: error - Invalid model specified');
});

it('handles validation errors whose message is a list of details (422)', function (): void {
    $mockResponse = createMistralMockResponse(422, [
        'object' => 'error',
        'message' => ['detail' => [['type' => 'float_type', 'loc' => ['body', 'top_p'], 'msg' => 'Input should be a valid number', 'input' => 'high']]],
        'type' => 'invalid_request_error',
        'param' => null,
        'code' => null,
    ]);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismException::class, 'Mistral Error [422]: invalid_request_error - {"detail":[{"type":"float_type","loc":["body","top_p"],"msg":"Input should be a valid number"}]}');
});

it('tells of an invalid field only its place and what is wrong with it', function (mixed $message, string $text): void {
    $data = ['object' => 'error', 'type' => 'invalid_request_error', 'message' => $message];
    $errors = [];

    try {
        $this->provider->handleRequestException('mistral-large', new RequestException(createMistralMockResponse(422, $data)));
    } catch (PrismException $e) {
        $errors[] = $e->getMessage();
    }

    Http::fake(['*' => Http::response($data)])->preventStrayRequests();

    try {
        Prism::text()->using('mistral', 'mistral-large')->withPrompt('Hello')->asText();
    } catch (PrismException $e) {
        $errors[] = $e->getMessage();
    }

    expect($errors)->toBe([
        'Mistral Error [422]: invalid_request_error - '.($text === '' ? 'Unknown error' : $text),
        'Mistral Error: [invalid_request_error] '.($text === '' ? 'unknown' : $text),
    ]);
})->with([
    'the value stands in several places' => [
        ['detail' => [['type' => 'value_error', 'loc' => ['body', 'messages', 0], 'msg' => 'Not allowed', 'input' => 'private', 'ctx' => ['error' => 'private', 'given' => ['private']], 'url' => 'private', 'other' => 'private']]],
        '{"detail":[{"type":"value_error","loc":["body","messages",0],"msg":"Not allowed"}]}',
    ],
    'two fields, without detail' => [
        [['type' => 'missing', 'loc' => ['body', 'model'], 'msg' => 'Field required', 'input' => ['private']], ['msg' => 'Second', 'input' => 'private']],
        '[{"type":"missing","loc":["body","model"],"msg":"Field required"},{"msg":"Second"}]',
    ],
    'one entry that is no list' => [['detail' => ['msg' => 'Only one', 'input' => 'private']], '{"detail":[{"msg":"Only one"}]}'],
    'parts of another form' => [['detail' => [['type' => ['private'], 'loc' => ['body', ['private']], 'msg' => 'Wrong']]], '{"detail":[{"loc":["body"],"msg":"Wrong"}]}'],
    'a text as detail' => [['detail' => 'Not found'], 'Not found'],
    'nothing that can be told' => [['input' => 'private', 'body' => ['private']], ''],
]);

it('handles errors without any error details', function (): void {
    $mockResponse = createMistralMockResponse(500, []);
    $exception = new RequestException($mockResponse);

    expect(fn () => $this->provider->handleRequestException('mistral-large', $exception))
        ->toThrow(PrismException::class, 'Mistral Error [500]: Unknown error');
});
