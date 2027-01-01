<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Closure;
use Prism\Prism\ValueObjects\Usage;

trait SumsCacheWrites
{
    /**
     * Adds up the cache writes of one lifetime. The sum is null when no step
     * reported it, and also when a step wrote to the cache without reporting
     * it: a sum of the other steps would be too low.
     *
     * @param  array<int, Usage>  $usages
     * @param  Closure(Usage): ?int  $lifetime
     */
    protected function sumCacheWrites(array $usages, Closure $lifetime): ?int
    {
        $sum = null;

        foreach ($usages as $usage) {
            $tokens = $lifetime($usage);

            if ($tokens !== null) {
                $sum = ($sum ?? 0) + $tokens;
            } elseif (($usage->cacheWriteInputTokens ?? 0) !== 0) {
                return null;
            }
        }

        return $sum;
    }
}
