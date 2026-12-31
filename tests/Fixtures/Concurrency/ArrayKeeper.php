<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use ArrayObject;

/** @extends ArrayObject<int, mixed> */
class ArrayKeeper extends ArrayObject
{
    public mixed $kept = null;
}
