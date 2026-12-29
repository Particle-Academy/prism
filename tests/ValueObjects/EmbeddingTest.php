<?php

declare(strict_types=1);

namespace Tests\ValueObjects;

use Prism\Prism\ValueObjects\Embedding;

it('takes a vector', function (): void {
    expect(Embedding::fromArray([0.1, -0.2, 3])->embedding)->toBe([0.1, -0.2, 3]);
});

it('takes back what toArray returns', function (): void {
    $embedding = new Embedding([0.1, -0.2, 3]);

    expect(Embedding::fromArray($embedding->toArray()))->toEqual($embedding);
});
