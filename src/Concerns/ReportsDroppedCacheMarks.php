<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Prism\Prism\ValueObjects\DroppedCacheMark;

trait ReportsDroppedCacheMarks
{
    protected ?Closure $cacheMarksReport = null;

    /**
     * Hear every cache mark this call drops, across every request of its tool
     * loop: called once for each request that dropped anything, before that
     * request is sent, with one DroppedCacheMark per mark, each carrying the
     * request's `step` (0 for the first). A tool result's marks (or a replayed
     * server tool result's) are reported in the first request that carries
     * it, and not again when a later request replays it; a breakpoint the
     * Anthropic budget drops is reported for every request it is dropped
     * from. Complete for every call, however often the same tool result was
     * sent before; only the log line is written once. If the hook throws, the
     * request is not sent and the exception reaches the caller. Never called
     * with an empty list, or for a payload that is only projected.
     *
     * @param  (Closure(list<DroppedCacheMark>): void)|null  $report
     */
    public function onCacheMarksDropped(?Closure $report): self
    {
        $this->cacheMarksReport = $report;

        return $this;
    }
}
