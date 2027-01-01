<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;

/**
 * @implements Arrayable<string, mixed>
 */
readonly class Usage implements Arrayable
{
    public function __construct(
        public int $promptTokens,
        public int $completionTokens,
        public ?int $cacheWriteInputTokens = null,
        public ?int $cacheReadInputTokens = null,
        public ?int $thoughtTokens = null,
        /** The part of cacheWriteInputTokens that was cached for 5 minutes. */
        public ?int $cacheWrite5mInputTokens = null,
        /** The part of cacheWriteInputTokens that was cached for 1 hour. */
        public ?int $cacheWrite1hInputTokens = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'cache_write_input_tokens' => $this->cacheWriteInputTokens,
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
            'thought_tokens' => $this->thoughtTokens,
            'cache_write_5m_input_tokens' => $this->cacheWrite5mInputTokens,
            'cache_write_1h_input_tokens' => $this->cacheWrite1hInputTokens,
        ];
    }
}
