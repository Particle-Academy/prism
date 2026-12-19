<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

/**
 * A cache mark a send dropped, and why: one per mark. The same shape as
 * prism-ts's and prism-py's DroppedCacheMark.
 *
 *   - `tool_output`: a mark inside what a tool returned (or inside a replayed
 *     server tool result), stripped before the wire on every provider. Carries
 *     the block `type` (`tool_result`, `web_search_tool_result`, ...) and the
 *     tool call `id`.
 *   - `derived` or `automatic`: a breakpoint placed from a cache hint, or the
 *     request's top-level `cache_control`, dropped to fit Anthropic's rules.
 *     Carries the `location` it held (`messages.5.content.1`, `cache_control`)
 *     and the `reason` (`breakpoint_limit` or `ttl_order`).
 *
 * `step` is the request it was dropped from: 0 for the first request of an
 * asText, asStream or asStructured call, one more for each later request of
 * its tool loop.
 */
class DroppedCacheMark
{
    public const ORIGIN_TOOL_OUTPUT = 'tool_output';

    public function __construct(
        public readonly string $origin,
        public readonly string $reason,
        public readonly ?string $type = null,
        public readonly ?string $id = null,
        public readonly ?string $location = null,
        public readonly int $step = 0,
    ) {}

    public static function toolOutput(string $type, string $id): self
    {
        return new self(self::ORIGIN_TOOL_OUTPUT, self::ORIGIN_TOOL_OUTPUT, type: $type, id: $id);
    }

    public static function breakpoint(string $origin, string $location, string $reason): self
    {
        return new self($origin, $reason, location: $location);
    }

    /** The same mark, in the request of the call's tool loop numbered $step. */
    public function atStep(int $step): self
    {
        return new self($this->origin, $this->reason, $this->type, $this->id, $this->location, $step);
    }

    /**
     * @return array{origin: string, reason: string, type: string|null, id: string|null, step: int}|array{origin: string, location: string|null, reason: string, step: int}
     */
    public function toArray(): array
    {
        if ($this->origin === self::ORIGIN_TOOL_OUTPUT) {
            return ['origin' => $this->origin, 'reason' => $this->reason, 'type' => $this->type, 'id' => $this->id, 'step' => $this->step];
        }

        return ['origin' => $this->origin, 'location' => $this->location, 'reason' => $this->reason, 'step' => $this->step];
    }
}
