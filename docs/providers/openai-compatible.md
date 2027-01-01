# OpenAI-compatible APIs

Many services and local servers, such as vLLM, LM Studio, llama.cpp and most gateways, offer the chat completions API of OpenAI. The `openai-compatible` driver works with them, without a provider of its own for each one.

If Prism has a provider for your service, use that one. It knows the details of the service.

## Configuration

Add an entry under `providers` in `config/prism.php` for each service, with a lowercase name of your choice:

```php
'providers' => [
    // ... other providers ...
    'my-vllm' => [
        'driver' => 'openai-compatible',
        'url' => env('MY_VLLM_URL', 'http://localhost:8000/v1'),
        'api_key' => env('MY_VLLM_API_KEY', ''),
    ],
],
```

Then use it by that name:

```php
use Prism\Prism\Facades\Prism;

$response = Prism::text()
    ->using('my-vllm', 'the-model-name')
    ->withPrompt('Explain quantum computing to a 5-year-old.')
    ->asText();
```

| Key | Description |
|---|---|
| `driver` | Always `openai-compatible` |
| `url` | Required. The base URL, without `/chat/completions` |
| `api_key` | Optional. Sent as a bearer token. Without it, no `Authorization` header is sent |
| `headers` | Optional. Extra headers for every request, as an array |

## Provider options

Everything in `withProviderOptions()` is added to the request as it is. Use it for settings that only your service knows:

```php
$response = Prism::text()
    ->using('my-vllm', 'the-model-name')
    ->withProviderOptions(['seed' => 42, 'top_k' => 20])
    ->withPrompt('Pick a name for a cat.')
    ->asText();
```

Some models take `max_completion_tokens` instead of `max_tokens`. Pass it here, and leave out `withMaxTokens()`.

## Limitations

The driver supports text generation, tools and image input. Streaming, structured output and embeddings are not supported yet.

What works also depends on the service and the model. Prism sends the same request to all of them, so a feature that yours does not support comes back as an error from the service.
