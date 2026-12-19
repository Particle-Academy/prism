<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * Stored provider content replayed with an assistant message could not be
 * sent as it is, so the request was not sent. The message names no id, tool
 * or content; the CODE is the contract.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this, and `code()` reads the same as on any coded refusal.
 */
class PrismStoredContentRefused extends PrismException
{
    public const CODE = 'unreplayable_stored_content';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? (
            'Stored provider content in this request could be read as something other than what '
            .'was checked (a key differing from another only in case or form, a type that is not '
            .'one plain lower-case name, or a block or item that does not belong where it is), so '
            .'it was not sent.'
        ));

        $this->withErrorCode(self::CODE);
    }

    #[\Override]
    public function code(): string
    {
        return self::CODE;
    }
}
