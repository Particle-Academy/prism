<?php

declare(strict_types=1);

namespace Prism\Prism\Exceptions;

class PrismUrlRefused extends PrismException
{
    public function __construct(protected readonly string $refusal, string $message)
    {
        parent::__construct($message);
    }

    /**
     * One of: `scheme_not_allowed`, `private_address_refused`,
     * `host_did_not_resolve`, `redirect_refused`, `too_many_redirects`,
     * `media_too_large`.
     */
    public function code(): string
    {
        return $this->refusal;
    }
}
