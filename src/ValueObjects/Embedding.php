<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;

/**
 * @implements Arrayable<string, mixed>
 */
class Embedding implements Arrayable
{
    /**
     * @param  array<int, int|string|float>  $embedding
     */
    public function __construct(
        public array $embedding
    ) {}

    /**
     * Takes the vector itself, or what `toArray()` returns.
     *
     * @param  array<int, int|string|float>|array{embedding: array<int, int|string|float>}  $embedding
     */
    public static function fromArray(array $embedding): self
    {
        if (isset($embedding['embedding']) && is_array($embedding['embedding'])) {
            return new self(embedding: $embedding['embedding']);
        }

        /** @var array<int, int|string|float> $embedding */
        return new self(embedding: $embedding);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'embedding' => $this->embedding,
        ];
    }
}
