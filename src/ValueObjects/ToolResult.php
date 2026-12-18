<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use Prism\Prism\Support\JsonMap;
use Prism\Prism\Support\ToolOutputMarks;

/**
 * @implements Arrayable<string, mixed>
 */
readonly class ToolResult implements Arrayable
{
    /**
     * Ids are strings; a host file without strict_types may coerce an int
     * before construction.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $result
     * @param  array<int, Artifact>  $artifacts
     */
    public function __construct(
        public string $toolCallId,
        public string $toolName,
        public array $args,
        public int|float|string|array|null $result,
        public ?string $toolCallResultId = null,
        public array $artifacts = [],
    ) {}

    /**
     * The output as a provider sends it: any cache_control inside it removed
     * and reported (tool output is data). Every provider map reads this, never
     * $result, so a new provider gets the strip by construction.
     *
     * @return int|float|string|array<array-key, mixed>|null
     */
    public function wireResult(): int|float|string|array|null
    {
        return ToolOutputMarks::forWire($this);
    }

    public function hasArtifacts(): bool
    {
        return $this->artifacts !== [];
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'tool_call_id' => $this->toolCallId,
            'tool_name' => $this->toolName,
            'args' => JsonMap::of($this->args),
            'result' => $this->result,
            'tool_call_result_id' => $this->toolCallResultId,
            'artifacts' => array_map(fn (Artifact $artifact): array => $artifact->toArray(), $this->artifacts),
        ];
    }
}
