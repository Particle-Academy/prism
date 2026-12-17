<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Prism\Prism\ValueObjects\DroppedCacheMark;

trait ReportsDroppedCacheMarks
{
    protected ?Closure $cacheMarksReport = null;

    /**
     * Hear every cache mark a send drops, before it is sent: one entry per
     * mark stripped from tool output, and on Anthropic per breakpoint the
     * budget gave up. Complete on every send, however often the same tool
     * result was sent before; only the log line is written once. Called only
     * when something was dropped, and possibly more than once per send (tool
     * output first, then each request body the provider builds). Never called
     * for a payload that is only projected.
     *
     * @param  (Closure(list<DroppedCacheMark>): void)|null  $report
     */
    public function onCacheMarksDropped(?Closure $report): self
    {
        $this->cacheMarksReport = $report;

        return $this;
    }
}
