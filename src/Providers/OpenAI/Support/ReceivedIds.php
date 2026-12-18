<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAI\Support;

use Prism\Prism\Exceptions\PrismException;

/**
 * The ids a Responses function call is received with. A call_id or item id
 * that is missing is given one when received; one that is there but is not
 * text is no id anything could pair by, and is refused before any tool runs,
 * complete or streamed.
 */
class ReceivedIds
{
    /**
     * @phpstan-assert string|null $callId
     * @phpstan-assert string|null $itemId
     *
     * @throws PrismException with code invalid_tool_call_id
     */
    public static function assertText(mixed $callId, mixed $itemId, int $index): void
    {
        if ($callId !== null && ! is_string($callId)) {
            throw (new PrismException(sprintf('OpenAI function call at output index %d requires a non-empty provider call_id.', $index)))
                ->withErrorCode('invalid_tool_call_id');
        }

        if ($itemId !== null && ! is_string($itemId)) {
            throw (new PrismException(sprintf('OpenAI function call at output index %d has an item id that is not text.', $index)))
                ->withErrorCode('invalid_tool_call_id');
        }
    }
}
