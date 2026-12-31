<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Laravel\SerializableClosure\SerializableClosure;

/** Makes what it sends when it is serialized. */
class RebuiltKeeper
{
    public mixed $kept = null;

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return ['kept' => new SerializableClosure(HandlerCases::twoOnOneLine()[1])];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        $this->kept = $data['kept'];
    }
}
