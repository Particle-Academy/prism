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
 * refuses rather than guess. When a tool is held by no live request (the
 * provider cloned or rebuilt it) and any live request carries a hook, it
 * refuses too: the call cannot be traced, so it may be one a hook must see.
 * When every live holder has no hook while a hook is live elsewhere (a
 * provider that rebuilt the tools into a request of its own), it refuses for
 * the same reason. With no hook anywhere, such a call runs as it always did. Nothing outlives the requests that put it here, so
 * one request's hook never reaches a later one under a long-lived worker.
 *
 * Removed with the array form in 0.159.0.
 */
class ToolDispatchHooks
{
    public const DEPRECATION = 'Prism: passing the tools array to the CallsTools entry points (callTools, callToolsWithPending, callToolsAndYieldEvents, callToolsAndYieldEventsWithPending) is deprecated and is removed in 0.159.0. Pass the Text or Structured request instead: $this->callTools($request, $toolCalls).';

    /** @var WeakMap<Tool, list<WeakReference<TextRequest|StructuredRequest>>>|null */
    protected static ?WeakMap $holders = null;

    /** @var WeakMap<TextRequest|StructuredRequest, true>|null live requests that carry a hook */
    protected static ?WeakMap $hooked = null;

    protected static bool $deprecationRaised = false;

    /**
     * @param  array<array-key, mixed>  $tools
     */
    public static function register(TextRequest|StructuredRequest $request, array $tools): void
    {
        // A hook is live while its request is, whether or not it holds tools.
        if ($request->toolDispatchHook() instanceof Closure) {
            if (! static::$hooked instanceof WeakMap) {
                /** @var WeakMap<TextRequest|StructuredRequest, true> $hooked */
                $hooked = new WeakMap;
                static::$hooked = $hooked;
            }

            static::$hooked[$request] = true;
        }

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
        $unattributed = false;

        foreach ($tools as $tool) {
            if (! $tool instanceof Tool) {
                continue;
            }

            $held = false;

            foreach (static::$holders instanceof WeakMap ? (static::$holders[$tool] ?? []) : [] as $holder) {
                $request = $holder->get();

                if ($request === null) {
                    continue;
                }

                $held = true;
                $hook = $request->toolDispatchHook();
                $agreed[$hook instanceof Closure ? spl_object_id($hook) : 'none'] = $hook;
            }

            $unattributed = $unattributed || ! $held;
        }

        // A tool no live request holds (cloned or rebuilt by the provider)
        // cannot be traced to its request. While any live request carries a
        // hook, that call may be one the hook must see, so it is refused.
        // Held only by hookless requests, while a hook is live elsewhere: a
        // provider may have rebuilt the tools into a request of its own, so
        // the hook that should see this call cannot be ruled out either.
        $hooklessOnly = $agreed !== [] && array_keys($agreed) === ['none'];

        if ($unattributed && static::hookIsLive()) {
            throw PrismException::coded(
                'unattributed_tool_dispatch_hook',
                'A beforeToolDispatch hook is registered, and these tools are not the instances any live request holds (a provider that clones or rebuilds its tools), so the deprecated tools-array form of CallsTools cannot apply it. Pass the request instead: callTools($request, $toolCalls).',
            );
        }

        if ($hooklessOnly && static::hookIsLive()) {
            throw PrismException::coded(
                'unattributed_tool_dispatch_hook',
                'A beforeToolDispatch hook is registered, and these tools are held only by requests with no beforeToolDispatch hook (a provider that rebuilds its tools into a request of its own), so the deprecated tools-array form of CallsTools cannot tell whether the hook applies. Attach the hook to that request, or pass the request instead: callTools($request, $toolCalls).',
            );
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

    /**
     * Whether any live request carries a beforeToolDispatch hook.
     */
    protected static function hookIsLive(): bool
    {
        if (! static::$hooked instanceof WeakMap) {
            return false;
        }

        foreach (static::$hooked as $request => $ignored) {
            if ($request->toolDispatchHook() instanceof Closure) {
                return true;
            }
        }

        return false;
    }
}
