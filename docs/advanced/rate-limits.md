# Handling Rate Limits

Handle rate-limit errors and use provider quota information to schedule requests.

## Provider support

Prism maps rate-limit responses to `PrismRateLimitedException` where the provider
integration implements that mapping. DeepSeek currently uses the generic
`PrismException` path; this does not imply that its API has no rate limits.

The exception's `rateLimits` array and response metadata contain
`ProviderRateLimit` objects when the integration can extract quota details.
OpenAI, Anthropic, Groq and Mistral parse provider-specific rate-limit headers; Gemini can extract quota details from an error payload. An array can be empty, so handle the exception even when no
quota buckets are available.

`$error->retryAfter` is an optional delay in seconds, separate from its quota buckets. Not every integration populates it, and a value of zero is not a promise of available capacity. Use a bounded queue/backoff policy when the provider supplies no usable delay.

Bucket names differ: Anthropic can report `input-tokens`/`output-tokens`, while Groq and Mistral use names such as `tokens`. Do not assume one bucket name works for every provider. Mistral reports a `tokens` and a `requests` bucket for each minute and sends no reset time, so their `resetsAt` is `null`. From an endpoint that still sends the older `ratelimitbysize-*` headers you get one `tokens` bucket, only when both its limit and remaining headers are present; a missing reset header is treated as zero seconds.

## The ProviderRateLimit value object

Throughout this guide, we'll talk about the `ProviderRateLimit` value object.

Each `ProviderRateLimit` has four properties:
- name - the bucket identifier assigned by the integration - e.g. "input-tokens"
- limit - the current limit set on your API key by the provider - e.g. for input-tokens, perhaps 80000
- remaining - how many you have left - e.g. for input-tokens if you have used 30000 out of your 80000 limit - this will be 50000
- resetsAt - a Carbon instance with the reset or retry time parsed from the provider response

`limit`, `remaining` and `resetsAt` can be `null` when the provider does not
report them. Check for a reset time before scheduling a retry from that value.

## Handling a rate limit hit

For integrations with the mapping described above, catch `PrismRateLimitedException` when a request is rate limited.

You can catch that exception, gracefully fail and inspect the `rateLimits` property which contains an array of `ProviderRateLimit`s. 

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Prism\Prism\Exceptions\PrismRateLimitedException;

try {
    Prism::text()
        ->using(Provider::Anthropic, 'claude-sonnet-5-5')
        ->withPrompt('Hello world!')
        ->asText();
}
catch (PrismRateLimitedException $e) {
    /** @var ProviderRateLimit $rate_limit */ 
    foreach ($e->rateLimits as $rate_limit) {
        // Loop through rate limits...
    }
    
    // Log, fail gracefully, etc.
}
```

### Reading the provider's error response

When the rate limit comes from an HTTP 429 response, `getPrevious()` returns the original `Illuminate\Http\Client\RequestException`, so you can read the provider's response body and headers. For a streamed request, read that body with `response->json()` rather than `response->body()`, which can come back empty; OpenRouter's streamed error body isn't available either way.

This matters for OpenAI, which also answers with a 429 when your account has run out of credit. The body tells the two apart: its `error.code` is `insufficient_quota` instead of `rate_limit_exceeded`. Waiting and retrying will not fix an exhausted quota.

```php
use Illuminate\Http\Client\RequestException;
use Prism\Prism\Exceptions\PrismRateLimitedException;

try {
    // Your request
}
catch (PrismRateLimitedException $e) {
    $previous = $e->getPrevious();

    if ($previous instanceof RequestException && $previous->response->json('error.code') === 'insufficient_quota') {
        // Out of credit: alert someone instead of retrying
    }
}
```

`getPrevious()` returns `null` when the rate limit arrives as an error event inside a stream rather than as an HTTP response.

### Figuring out which rate limit you have hit

Providers can enforce separate limits for requests, input tokens and output tokens. A response may report several limits, including ones that have not been exhausted.

When the provider reports an exhausted bucket with `remaining` set to 0, you can find it as follows. A missing value does not mean that capacity is available:

```php 
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Illuminate\Support\Arr;
use Prism\Prism\Exceptions\PrismRateLimitedException;

try {
    // Your request
}
catch (PrismRateLimitedException $e) {
    $hit_limit = Arr::first($e->rateLimits, fn(ProviderRateLimit $rate_limit) => $rate_limit->remaining === 0);
}
```

An input-token bucket can have capacity remaining that is insufficient for your
next request. For example, a reported `remaining` value of 5,000 is less than an
estimated request size of 6,000 tokens. Do not rely only on a zero check.

Here, you may need to implement some logic to approximate how many tokens your request will use before sending it, and then test against that:

```php 
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Illuminate\Support\Arr;
use Prism\Prism\Exceptions\PrismRateLimitedException;

try {
    // Your request
}
catch (PrismRateLimitedException $e) {
    $input_token_limit = Arr::first($e->rateLimits, fn(ProviderRateLimit $rate_limit) => $rate_limit->name === 'input-tokens');

    // $your_token_estimate is calculated by your application.
    if ($input_token_limit?->remaining !== null && $input_token_limit->remaining < $your_token_estimate) {
        // Handle
    }
}
```

Estimate token use with a tokenizer appropriate for your model when the provider does not expose a token-counting endpoint.

When `resetsAt` is available, use it to delay further requests for that bucket. Otherwise, use the provider's retry guidance or your application's backoff policy.

If you aren't sure where to start with that, check out the [What should you do with rate limit information](#what-should-you-do-with-rate-limit-information) section below.

## Dynamic rate limiting

Supported integrations can also include quota information on successful
responses. The array is empty when those details are unavailable:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\ValueObjects\ProviderRateLimit;

$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-sonnet-5-5')
    ->withPrompt('Hello world!')
    ->asText();
    
/** @var ProviderRateLimit $rate_limit */ 
foreach ($response->meta->rateLimits as $rate_limit) {
    // Handle
}

```

Armed with that information, you'll probably want to [update your app's rate limiter(s)](#what-should-you-do-with-rate-limit-information).

## What should you do with rate limit information?

Apply rate limits in your application or queue to delay requests until capacity is available.

You should take a look at the [rate limiting](https://laravel.com/docs/13.x/rate-limiting) docs, and if you are firing requests from your queue, check out the [job middleware](https://laravel.com/docs/13.x/queues#job-middleware) docs.

You should implement a rate limiter / job middleware for each of the provider rate limits your application typically hits.
