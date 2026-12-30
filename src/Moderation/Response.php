<?php

declare(strict_types=1);

namespace Prism\Prism\Moderation;

use Illuminate\Contracts\Support\Arrayable;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Support\TraceArguments;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ModerationResult;
use Throwable;

/**
 * @implements Arrayable<string, mixed>
 */
readonly class Response implements Arrayable
{
    /**
     * @param  ModerationResult[]  $results
     * @param  array<string,mixed>|null  $raw
     */
    public function __construct(
        public array $results,
        public Meta $meta,
        public ?array $raw = null
    ) {}

    /**
     * Check if any of the results are flagged
     *
     * @throws PrismException when there are no results
     */
    public function isFlagged(): bool
    {
        return $this->firstFlagged() instanceof ModerationResult;
    }

    /**
     * Get the first flagged result, if any
     *
     * @throws PrismException when there are no results
     */
    public function firstFlagged(): ?ModerationResult
    {
        return $this->flagged()[0] ?? null;
    }

    /**
     * Get all flagged results
     *
     * @return array<int, ModerationResult>
     *
     * @throws PrismException when there are no results: that is content nobody checked, not clean content
     */
    public function flagged(): array
    {
        try {
            if ($this->results === []) {
                throw new PrismException('The moderation response has no results, so it does not say whether the content was flagged.');
            }

            $flagged = [];

            foreach ($this->results as $result) {
                if ($result->flagged) {
                    $flagged[] = $result;
                }
            }

            return $flagged;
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
            'results' => array_map(fn (ModerationResult $result): array => $result->toArray(), $this->results),
            'meta' => $this->meta->toArray(),
            'raw' => $this->raw,
        ];
    }
}
