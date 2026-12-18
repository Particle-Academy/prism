<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

/**
 * Stored provider content replayed with an assistant message did not belong
 * to it, so the request was not sent. The message names no id, tool or
 * content; the CODE is the contract.
 *
 * A METHOD rather than a property, as on `PrismUrlRefused`: `Exception::$code`
 * is an untyped int, and a subclass cannot redeclare it as a string.
 *
 * Extends `PrismException`, so a caller who already catches that keeps
 * catching this.
 */
class PrismStoredContentRefused extends PrismException
{
    public const CODE = 'unreplayable_stored_content';

    public function __construct()
    {
        parent::__construct(
            'Stored provider content in this request holds a tool call that is not one of the '
            .'calls of its turn, or a block or item that does not belong where it is, so the '
            .'request was not sent.'
        );
    }

    public function code(): string
    {
        return self::CODE;
    }
}
