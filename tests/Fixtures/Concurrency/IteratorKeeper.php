<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use ArrayIterator;

/** @extends ArrayIterator<int, mixed> */
class IteratorKeeper extends ArrayIterator
{
    public mixed $kept = null;
}
