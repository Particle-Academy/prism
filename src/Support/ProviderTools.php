<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\ProviderTool;

/**
 * Provider tools (`withProviderTools()`) are sent as asked, or not at all.
 */
class ProviderTools
{
    /**
     * Refuses a request carrying provider tools for a provider (or API
     * format) with no mapping for them, before anything is sent: without
     * them it would be a different request from the one asked for.
     *
     * @throws PrismException with code provider_tools_unsupported
     */
    public static function refuseUnsupported(TextRequest|StructuredRequest $request, string $provider): void
    {
        if ($request->providerTools() !== []) {
            throw PrismException::coded('provider_tools_unsupported', sprintf(
                '%s has no mapping for provider tools, so the request was not sent.',
                $provider,
            ));
        }
    }

    /**
     * A provider tool's options, refused when one names a key the tool's own
     * fields set ($reserved): spread after them, it would replace the
     * declared `type` or `name`.
     *
     * @param  list<string>  $reserved
     * @return array<string, mixed>
     *
     * @throws PrismException with code reserved_provider_tool_option
     */
    public static function options(ProviderTool $tool, array $reserved): array
    {
        foreach ($reserved as $key) {
            if (array_key_exists($key, $tool->options)) {
                throw PrismException::coded('reserved_provider_tool_option', sprintf(
                    'A provider tool option may not set `%s`; set it on the provider tool itself.',
                    $key,
                ));
            }
        }

        return $tool->options;
    }
}
