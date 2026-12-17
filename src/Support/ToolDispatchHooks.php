<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Closure;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use WeakMap;
use WeakReference;

/**
 * Which beforeToolDispatch hook governs a set of Tool instances, for callers of
 * the deprecated tools-array form of the CallsTools entry points.
 *
 * The array form receives tools, not the request that carried the hook. Every
 * request therefore registers itself against its Tool instances here, weakly:
 * a request is a holder only while it is alive. The array form takes the hook
 * every LIVE holder of those tools agrees on. When live holders disagree (two
 * requests with different hooks, or one with a hook and one without), it
 * refuses rather than guess. Nothing outlives the requests that put it here, so
 * one request's hook never reaches a later one under a long-lived worker.
 *
 * Removed with the array form in 0.159.0.
 */
class ToolDispatchHooks
{
    public const DEPRECATION = 'Prism: passing the tools array to the CallsTools entry points (callTools, callToolsWithPending, callToolsAndYieldEvents, callToolsAndYieldEventsWithPending) is deprecated and is removed in 0.159.0. Pass the Text or Structured request instead: $this->callTools($request, $toolCalls).';

    /** @var WeakMap<Tool, list<WeakReference<TextRequest|StructuredRequest>>>|null */
    protected static ?WeakMap $holders = null;

    protected static bool $deprecationRaised = false;

    /**
     * @param  array<array-key, mixed>  $tools
     */
    public static function register(TextRequest|StructuredRequest $request, array $tools): void
    {
        if ($tools === []) {
            return;
        }

        if (! static::$holders instanceof WeakMap) {
            /** @var WeakMap<Tool, list<WeakReference<TextRequest|StructuredRequest>>> $fresh */
            $fresh = new WeakMap;
            static::$holders = $fresh;
        }

        foreach ($tools as $tool) {
            if (! $tool instanceof Tool) {
                continue;
            }

            $live = array_values(array_filter(
                static::$holders[$tool] ?? [],
                fn (WeakReference $holder): bool => $holder->get() !== null,
            ));
            $live[] = WeakReference::create($request);

            static::$holders[$tool] = $live;
        }
    }

    /**
     * The hook every live request holding these tools agrees on, or null.
     *
     * @param  array<array-key, mixed>  $tools
     *
     * @throws PrismException when live requests holding these tools carry different hooks
     */
    public static function for(array $tools): ?Closure
    {
        $agreed = [];

        foreach ($tools as $tool) {
            if (! $tool instanceof Tool) {
                continue;
            }
            if (! static::$holders instanceof WeakMap) {
                continue;
            }
            if (! isset(static::$holders[$tool])) {
                continue;
            }
            foreach (static::$holders[$tool] as $holder) {
                $request = $holder->get();

                if ($request === null) {
                    continue;
                }

                $hook = $request->toolDispatchHook();
                $agreed[$hook instanceof Closure ? spl_object_id($hook) : 'none'] = $hook;
            }
        }

        if (count($agreed) > 1) {
            throw PrismException::coded(
                'ambiguous_tool_dispatch_hook',
                'These tools are held by requests with different beforeToolDispatch hooks, so the deprecated tools-array form of CallsTools cannot tell which applies. Pass the request instead: callTools($request, $toolCalls).',
            );
        }

        return $agreed === [] ? null : array_values($agreed)[0];
    }

    /**
     * Raises the deprecation for the tools-array form once per process.
     */
    public static function deprecateToolsArray(): void
    {
        if (static::$deprecationRaised) {
            return;
        }

        static::$deprecationRaised = true;

        trigger_error(static::DEPRECATION, E_USER_DEPRECATED);
    }
}
