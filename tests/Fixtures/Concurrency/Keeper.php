<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

class Keeper
{
    public function __construct(public mixed $kept = null) {}
}
