<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Every cache mark one asText / asStream / asStructured call drops, across
 * every request its tool loop builds.
 *
 * A request's drops are recorded while its body is built and handed to the
 * caller's onCacheMarksDropped() hook just before it is sent, by middleware
 * every Prism client carries: one call per request that dropped anything,
 * each mark carrying the request's step (0 for the first request of the call,
 * then one more for each later request of its tool loop). A tool result's
 * marks, keyed by its type and tool call id, are recorded only in the first
 * request that carries it; a breakpoint the budget drops is recorded in every
 * request it is dropped from. If the hook throws, that request and every later
 * one in the call is not sent, and the exception reaches the caller.
 *
 * @internal
 */
class CacheMarkLedger
{
    /** @var list<self> the ledgers of the calls in progress, innermost last */
    protected static array $sending = [];

    protected int $step = 0;

    /** @var array<string, true> */
    protected array $seen = [];

    /** @var list<DroppedCacheMark> recorded, not yet handed to the hook */
    protected array $pending = [];

    /** @var list<DroppedCacheMark> handed to the hook (or, with none, past a send) */
    protected array $reported = [];

    protected ?Throwable $failed = null;

    /**
     * @param  (Closure(list<DroppedCacheMark>): void)|null  $hook
     */
    public function __construct(
        protected readonly ?Closure $hook = null,
        protected readonly bool $records = true,
    ) {}

    /** A ledger that records nothing: for a payload that is only projected. */
    public static function silent(): self
    {
        return new self(records: false);
    }

    /**
     * Runs $send with this ledger as the one the next Prism send reports to.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public function during(Closure $send): mixed
    {
        static::$sending[] = $this;

        try {
            return $send();
        } finally {
            array_pop(static::$sending);
        }
    }

    /** The middleware every Prism client carries: reports a request's drops before it goes out. */
    public static function middleware(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $ledger = static::$sending === [] ? null : static::$sending[array_key_last(static::$sending)];
            $ledger?->beforeSend();

            return $handler($request, $options);
        };
    }

    /** The tool loop moved on: the next request built is a later step. */
    public function nextStep(): void
    {
        $this->step++;
    }

    /**
     * Records $marks for the request being built. Tool output marks of a
     * type and id already recorded in this call are skipped; breakpoints are
     * always recorded.
     *
     * @param  list<DroppedCacheMark>  $marks
     */
    public function record(array $marks): void
    {
        if (! $this->records) {
            return;
        }

        $fresh = [];

        foreach ($marks as $mark) {
            if ($mark->origin !== DroppedCacheMark::ORIGIN_TOOL_OUTPUT) {
                $this->pending[] = $mark->atStep($this->step);

                continue;
            }

            $key = $mark->type."\0".$mark->id;

            if (isset($this->seen[$key])) {
                continue;
            }

            $fresh[$key] = true;
            $this->pending[] = $mark->atStep($this->step);
        }

        $this->seen += $fresh;
    }

    /** Records $count marks stripped from one tool result. */
    public function recordToolOutput(string $type, string $id, int $count): void
    {
        $this->record(array_fill(0, $count, DroppedCacheMark::toolOutput($type, $id)));
    }

    /**
     * Everything recorded in this call so far, in step order.
     *
     * @return list<DroppedCacheMark>
     */
    public function all(): array
    {
        return [...$this->reported, ...$this->pending];
    }

    /** Hands the request's drops to the hook; a hook that threw stops every later send. */
    protected function beforeSend(): void
    {
        if ($this->failed instanceof Throwable) {
            throw $this->failed;
        }

        if ($this->pending === []) {
            return;
        }

        $marks = $this->pending;
        $this->pending = [];

        if ($this->hook instanceof Closure) {
            try {
                ($this->hook)($marks);
            } catch (Throwable $e) {
                $this->failed = $e;

                throw $e;
            }
        }

        $this->reported = [...$this->reported, ...$marks];
    }
}
