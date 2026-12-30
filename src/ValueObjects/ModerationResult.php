<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\JsonMap;
use Prism\Prism\Support\TraceArguments;
use Throwable;

/**
 * @implements Arrayable<string, mixed>
 */
readonly class ModerationResult implements Arrayable
{
    /**
     * @param  array<string, bool>  $categories
     * @param  array<string, float>  $categoryScores
     */
    public function __construct(
        public bool $flagged,
        public array $categories,
        public array $categoryScores,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PrismException when `flagged` is not true or false: that is content nobody checked
     */
    public static function fromArray(array $data): self
    {
        try {
            if (! is_bool($data['flagged'] ?? null)) {
                throw new PrismException('A moderation result does not say whether the content was flagged.');
            }

            return new self(
                flagged: $data['flagged'],
                categories: data_get($data, 'categories', []) ?: [],
                categoryScores: data_get($data, 'category_scores', []) ?: [],
            );
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'flagged' => $this->flagged,
            'categories' => JsonMap::of($this->categories),
            'category_scores' => JsonMap::of($this->categoryScores),
        ];
    }
}
