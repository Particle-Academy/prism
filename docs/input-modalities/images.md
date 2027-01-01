# Images

Prism supports including images in your messages for vision analysis for most providers.

See the [provider support table](/getting-started/introduction.html#provider-support) to check whether Prism supports your chosen provider.

Note however that provider support may differ by model. If you receive error messages with a provider that Prism indicates is supported, check the provider's documentation as to whether the model you are using supports images.

## Getting started

To add an image to your prompt, use the `withPrompt` method with an `Image` value object:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Enums\Provider;
use Prism\Prism\ValueObjects\Media\Image;

// From a local path
$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withPrompt(
        "What's in this image?",
        [Image::fromLocalPath(path: '/path/to/image.jpg')]
    )
    ->asText();

// From a path on a storage disk
$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withPrompt(
        "What's in this image?",
        [Image::fromStoragePath(
            path: '/path/to/image.jpg',
            diskName: 'my-disk' // optional - omit/null for default disk
        )]
    )
    ->asText();

// From a URL
$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withPrompt(
        'Analyze this diagram:',
        [Image::fromUrl(url: 'https://example.com/diagram.png')]
    )
    ->asText();

// From base64
$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withPrompt(
        'Analyze this diagram:',
        [Image::fromBase64(base64: base64_encode(file_get_contents('/path/to/image.jpg')))]
    )
    ->asText();

// From raw content
$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withPrompt(
        'Analyze this diagram:',
        [Image::fromRawContent(rawContent: file_get_contents('/path/to/image.jpg'))]
    )
    ->asText();
```

## Alternative: Using withMessages

You can also include images using the message-based approach:

```php
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Media\Image;

$message = new UserMessage(
    "What's in this image?",
    [Image::fromLocalPath(path: '/path/to/image.jpg')]
);

$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-3-5-sonnet-20241022')
    ->withMessages([$message])
    ->asText();
```

## Customizing Image Filenames

When uploading images, you can provide a custom filename using the fluent `as()` method. This is particularly useful when working with multiple images, as it makes your API requests more readable and helps with debugging:

```php
use Prism\Prism\ValueObjects\Media\Image;

$response = Prism::image()
    ->using('openai', 'gpt-image-1')
    ->withPrompt('Edit these images', [
        Image::fromLocalPath('path/to/photo1.png')->as('original-photo.png'),
        Image::fromLocalPath('path/to/photo2.png')->as('reference-image.png'),
    ])
    ->generate();
```

Without custom filenames, images are automatically named using a default pattern. The `as()` method lets you provide meaningful names that make your code more self-documenting.

## Fetching a URL you did not choose

`fetchUrlContent()` requests any URL it is given. When the URL comes from a user or from a model, use `fetchPublicUrlContent()` instead:

```php
use Prism\Prism\Exceptions\PrismUrlRefused;
use Prism\Prism\ValueObjects\Media\Image;

try {
    $image = Image::fromUrl($request->input('image_url'))->fetchPublicUrlContent();
} catch (PrismUrlRefused $e) {
    return back()->withErrors(['image_url' => $e->code()]);
}
```

It works on every media type, and only downloads when:

- the URL, and every redirect, is `http` or `https` and points to a public address. A host name is refused when any of its addresses is private, local or reserved
- there are at most 5 redirects (`maxRedirects`)
- the content is at most 32 MiB (`maxBytes`)
- the whole download fits in `prism.request_timeout`

Otherwise it throws a `PrismUrlRefused` with one of these codes: `scheme_not_allowed`, `private_address_refused`, `host_did_not_resolve`, `redirect_refused`, `too_many_redirects` or `media_too_large`. A failed or late download, or an error response, throws a `PrismException`.

The download goes to the addresses that were checked, so a host name that resolves to something else a moment later makes no difference. This does not work through a proxy, because the proxy looks the name up itself. If your application uses one for outgoing requests, let the proxy refuse internal hosts. Network rules are good advice in any case for a server that must not reach them.

This call needs the `curl` PHP extension with libcurl 7.59.0 or later. To look names up in another way, bind your own `Prism\Prism\Support\HostResolver` in the container.

## Transfer mediums

Providers are not consistent in their support of sending raw contents, base64 and/or URLs (as noted above).

Prism tries to smooth over these rough edges, but its not always possible.

### Supported conversions
- Where a provider does not support URLs: call `fetchUrlContent()` on the media first, and Prism will send the content as base64 or rawContent. Prism does not download a URL by itself. `fetchUrlContent()` requests the URL from your server without any checks, so only use it with a URL you trust.
- Where you provide a file, base64 or rawContent: Prism will switch between base64 and rawContent depending on what the provider accepts.

### Limitations
- Where a provider only supports URLs: if you provide a file path, raw contents or base64, for security reasons Prism does not create a URL for you and your request will fail.
