<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Collection;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\StructuredMode;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\ToolDispatchHooks;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolDispatch;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;

/*
|--------------------------------------------------------------------------
| The deprecated tools-array form of CallsTools goes through the same guard
|--------------------------------------------------------------------------
|
| A third-party provider written before 0.157 hands `$request->tools()` to
| callTools(). These tests enter where that provider is entered -- a real
| Prism::text() call against a provider registered with extend() -- and judge
| only whether the tool ran and what the call was answered with.
|
*/

class LegacyArrayFormProvider extends Provider
{
    use CallsTools;

    /** @var array<int, ToolResult> */
    public static array $results = [];

    public static bool $stream = false;

    /** A provider that clones its tools before dispatching them. */
    public static bool $clone = false;

    /** A provider that rebuilds its tools into a hookless request of its own. */
    public static bool $rebuild = false;

    /** @var list<TextRequest> */
    public static array $ownRequests = [];

    public function structured(StructuredRequest $request): StructuredResponse
    {
        self::$results = $this->callTools($request->tools(), [new ToolCall('call_1', 'delete_files', ['path' => '/srv'])]);

        return new StructuredResponse(
            steps: new Collection,
            text: '{}',
            structured: [],
            finishReason: FinishReason::Stop,
            usage: new Usage(0, 0),
            meta: new Meta('legacy', 'legacy'),
            toolResults: self::$results,
        );
    }

    public function text(TextRequest $request): TextResponse
    {
        $calls = [new ToolCall('call_1', 'delete_files', ['path' => '/srv'])];

        if (self::$stream) {
            $results = [];

            foreach ($this->callToolsAndYieldEvents($request->tools(), $calls, 'message', $results) as $ignored) {
                // Drain.
            }

            self::$results = $results;
        } else {
            $tools = self::$clone || self::$rebuild ? array_map(fn (Tool $tool): Tool => clone $tool, $request->tools()) : $request->tools();
            if (self::$rebuild) {
                self::$ownRequests[] = new TextRequest(model: 'own', tools: $tools);
            }
            self::$results = $this->callTools($tools, $calls);
        }

        return new TextResponse(
            steps: new Collection,
            text: '',
            finishReason: FinishReason::Stop,
            toolCalls: $calls,
            toolResults: self::$results,
            usage: new Usage(0, 0),
            meta: new Meta('legacy', 'legacy'),
            messages: new Collection,
        );
    }
}

function arrayShimTool(int &$ran): Tool
{
    return (new Tool)->as('delete_files')->for('Delete files')
        ->withStringParameter('path', 'Path')
        ->using(function (string $path) use (&$ran): string {
            $ran++;

            return 'deleted '.$path;
        });
}

function resetArrayShimDeprecation(): void
{
    (new \ReflectionProperty(ToolDispatchHooks::class, 'deprecationRaised'))->setValue(null, false);
}

beforeEach(function (): void {
    LegacyArrayFormProvider::$results = [];
    LegacyArrayFormProvider::$stream = false;
    LegacyArrayFormProvider::$clone = false;
    LegacyArrayFormProvider::$rebuild = false;
    LegacyArrayFormProvider::$ownRequests = [];
    resetArrayShimDeprecation();
    app(PrismManager::class)->extend('legacy-array-form', fn (): LegacyArrayFormProvider => new LegacyArrayFormProvider, replace: true);
});

it('blocks a call made through the array form when the hook refuses it', function (bool $stream): void {
    LegacyArrayFormProvider::$stream = $stream;
    $ran = 0;

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->beforeToolDispatch(fn (ToolDispatch $dispatch): string => 'Not here.')
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(0)
        ->and(LegacyArrayFormProvider::$results)->toHaveCount(1)
        ->and(LegacyArrayFormProvider::$results[0]->result)->toBe('Not here.');
})->with(['callTools' => false, 'callToolsAndYieldEvents' => true]);

it('shows a counting hook the array-form call exactly once, then runs it', function (bool $stream): void {
    LegacyArrayFormProvider::$stream = $stream;
    $ran = 0;
    $seen = [];

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen): ?string {
            $seen[] = [$dispatch->toolCallId, $dispatch->toolName, $dispatch->arguments];

            return null;
        })
        ->withPrompt('clean up')
        ->asText();

    expect($seen)->toBe([['call_1', 'delete_files', ['path' => '/srv']]])
        ->and($ran)->toBe(1);
})->with(['callTools' => false, 'callToolsAndYieldEvents' => true]);

it('does not run the call when the hook throws on the array form', function (): void {
    $ran = 0;

    expect(fn () => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->beforeToolDispatch(fn (): never => throw new \RuntimeException('policy down'))
        ->withPrompt('clean up')
        ->asText())->toThrow(\RuntimeException::class, 'policy down');

    expect($ran)->toBe(0);
});

it('runs exactly as before when no hook is set', function (): void {
    $ran = 0;

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(1)
        ->and(LegacyArrayFormProvider::$results[0]->result)->toBe('deleted /srv');
});

it('refuses when live requests holding the same tool carry different hooks', function (): void {
    $ran = 0;
    $tool = arrayShimTool($ran);
    // Another live request holds the same tool with a different hook.
    $other = new TextRequest(model: 'other', tools: [$tool], toolDispatchHook: fn (): null => null);

    expect(fn () => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([$tool])
        ->beforeToolDispatch(fn (): string => 'Not here.')
        ->withPrompt('clean up')
        ->asText())->toThrow(PrismException::class, 'different beforeToolDispatch hooks');

    expect($ran)->toBe(0);
    unset($other);
});

it('refuses when another live request holds the same tool without a hook', function (): void {
    $ran = 0;
    $tool = arrayShimTool($ran);
    $other = new TextRequest(model: 'other', tools: [$tool]);

    expect(fn () => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([$tool])
        ->beforeToolDispatch(fn (): string => 'Not here.')
        ->withPrompt('clean up')
        ->asText())->toThrow(PrismException::class, 'different beforeToolDispatch hooks');

    expect($ran)->toBe(0);
    unset($other);
});

it('forgets a request once it is gone, so its hook never reaches a later one', function (): void {
    $ran = 0;
    $tool = arrayShimTool($ran);
    $earlier = new TextRequest(model: 'earlier', tools: [$tool], toolDispatchHook: fn (): string => 'Refused by an earlier request.');
    unset($earlier);
    gc_collect_cycles();

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([$tool])
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(1);
});

it('raises the deprecation once per process, naming the migration and the removal', function (): void {
    $raised = [];
    set_error_handler(function (int $level, string $message) use (&$raised): bool {
        $raised[] = [$level, $message];

        return true;
    }, E_USER_DEPRECATED);

    try {
        foreach ([1, 2] as $ignored) {
            $ran = 0;
            Prism::text()->using('legacy-array-form', 'model')
                ->withTools([arrayShimTool($ran)])
                ->withPrompt('clean up')
                ->asText();
        }
    } finally {
        restore_error_handler();
    }

    expect($raised)->toHaveCount(1)
        ->and($raised[0][0])->toBe(E_USER_DEPRECATED)
        ->and($raised[0][1])->toContain('callTools($request, $toolCalls)')
        ->and($raised[0][1])->toContain('removed in 0.159.0');
});

it('skips a holder that died since it registered, before any request prunes it', function (): void {
    $ran = 0;
    $tool = arrayShimTool($ran);
    $earlier = new TextRequest(model: 'earlier', tools: [$tool], toolDispatchHook: fn (): string => 'Refused by an earlier request.');
    unset($earlier);
    gc_collect_cycles();

    // No request has registered since, so the dead reference is still held.
    expect(ToolDispatchHooks::for([$tool]))->toBeNull();
});

it('applies the hook to an array-form call from a structured request', function (): void {
    $ran = 0;
    $seen = 0;
    $schema = new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']);

    @Prism::structured()->using('legacy-array-form', 'model')
        ->withSchema($schema)
        ->withTools([arrayShimTool($ran)])
        ->beforeToolDispatch(function () use (&$seen): string {
            $seen++;

            return 'Not here.';
        })
        ->withPrompt('clean up')
        ->asStructured();

    expect($ran)->toBe(0)
        ->and($seen)->toBe(1)
        ->and(LegacyArrayFormProvider::$results[0]->result)->toBe('Not here.');
});

it('prunes a dead holder when a tool is registered again, so holders do not pile up', function (): void {
    $ran = 0;
    $tool = arrayShimTool($ran);

    foreach (range(1, 5) as $i) {
        $request = new TextRequest(model: "m{$i}", tools: [$tool]);
        unset($request);
        gc_collect_cycles();
    }

    $live = new TextRequest(model: 'live', tools: [$tool]);
    $holders = (new \ReflectionProperty(ToolDispatchHooks::class, 'holders'))->getValue();

    expect($holders[$tool])->toHaveCount(1)
        ->and($holders[$tool][0]->get())->toBe($live);
});

it('refuses a cloned-tools call while a hooked request is live, and runs nothing', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $ran = 0;
    $asked = 0;

    try {
        @Prism::text()->using('legacy-array-form', 'model')
            ->withTools([arrayShimTool($ran)])
            ->beforeToolDispatch(function () use (&$asked): ?string {
                $asked++;

                return null;
            })
            ->withPrompt('clean up')
            ->asText();
        $this->fail('expected a refusal');
    } catch (PrismException $e) {
        expect($e->errorCode())->toBe('unattributed_tool_dispatch_hook')
            ->and($e->getMessage())->toContain('not the instances any live request holds');
        expect($e->getMessage())->not->toContain('held only by requests with no beforeToolDispatch hook');
    }

    expect($ran)->toBe(0)
        ->and($asked)->toBe(0)
        ->and(LegacyArrayFormProvider::$results)->toBe([]);
});

it('refuses a cloned-tools call when the live hook belongs to another request', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $ran = 0;
    $other = new TextRequest(model: 'other', tools: [arrayShimTool($ran)], toolDispatchHook: fn (): string => 'Not here.');

    expect(fn () => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText())->toThrow(PrismException::class, 'not the instances any live request holds');

    expect($ran)->toBe(0);
    unset($other);
});

it('runs a cloned-tools call as before when no hook is registered anywhere', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $ran = 0;

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(1)
        ->and(LegacyArrayFormProvider::$results[0]->result)->toBe('deleted /srv');
});

it('runs a cloned-tools call once the hooked request is gone', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $ran = 0;
    $earlier = new TextRequest(model: 'earlier', tools: [arrayShimTool($ran)], toolDispatchHook: fn (): string => 'Not here.');
    unset($earlier);
    gc_collect_cycles();

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(1);
});

it('still asks the hook when a hooked request was cloned and the original is gone', function (): void {
    $ran = 0;
    $asked = 0;
    $original = new TextRequest(model: 'm', tools: [arrayShimTool($ran)], toolDispatchHook: function () use (&$asked): string {
        $asked++;

        return 'Vetoed.';
    });
    $clone = clone $original;
    unset($original);
    gc_collect_cycles();

    @(new LegacyArrayFormProvider)->text($clone);

    expect($ran)->toBe(0)
        ->and($asked)->toBe(1)
        ->and(LegacyArrayFormProvider::$results[0]->result)->toBe('Vetoed.');
});

it('still asks the hook when a hooked structured request was cloned and the original is gone', function (): void {
    $ran = 0;
    $asked = 0;
    $original = new StructuredRequest(
        systemPrompts: [], model: 'm', providerKey: 'legacy-array-form', prompt: 'p', messages: [],
        maxTokens: null, temperature: null, topP: null, topK: null, clientOptions: [], clientRetry: [0],
        schema: new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']),
        mode: StructuredMode::Auto, tools: [arrayShimTool($ran)], toolChoice: null, maxSteps: 1,
        toolDispatchHook: function () use (&$asked): string {
            $asked++;

            return 'Vetoed.';
        },
    );
    $clone = clone $original;
    unset($original);
    gc_collect_cycles();

    @(new LegacyArrayFormProvider)->structured($clone);

    expect($ran)->toBe(0)
        ->and($asked)->toBe(1);
});

it('refuses a cloned-tools call while the only live hook is on a cloned request', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $ran = 0;
    $original = new TextRequest(model: 'm', tools: [arrayShimTool($ran)], toolDispatchHook: fn (): string => 'Vetoed.');
    $clone = clone $original;
    unset($original);
    gc_collect_cycles();

    expect(fn (): mixed => @(new LegacyArrayFormProvider)->text($clone))
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('unattributed_tool_dispatch_hook');
        });
    expect($ran)->toBe(0);
});

it('counts a hooked request that holds no tools as a live hook', function (): void {
    LegacyArrayFormProvider::$clone = true;
    $hookedWithoutTools = new TextRequest(model: 'm', toolDispatchHook: fn (): string => 'Vetoed.');
    $ran = 0;

    expect(fn (): mixed => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText())
        ->toThrow(function (PrismException $e): void {
            expect($e->errorCode())->toBe('unattributed_tool_dispatch_hook');
        });
    expect($ran)->toBe(0);
    unset($hookedWithoutTools);
});

it('refuses when a provider rebuilds the tools into a hookless request of its own while a hook is live', function (): void {
    LegacyArrayFormProvider::$rebuild = true;
    $ran = 0;
    $asked = 0;

    expect(fn (): mixed => @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->beforeToolDispatch(function () use (&$asked): string {
            $asked++;

            return 'Vetoed.';
        })
        ->withPrompt('clean up')
        ->asText())
        ->toThrow(function (PrismException $e): void {
            // The message names this cause, not the untraceable-tools one.
            expect($e->errorCode())->toBe('unattributed_tool_dispatch_hook')
                ->and($e->getMessage())->toContain('held only by requests with no beforeToolDispatch hook');
            expect($e->getMessage())->not->toContain('not the instances any live request holds');
        });

    expect($ran)->toBe(0)
        ->and($asked)->toBe(0);
});

it('runs a rebuilt-tools call as before when no hook is live anywhere', function (): void {
    LegacyArrayFormProvider::$rebuild = true;
    $ran = 0;

    @Prism::text()->using('legacy-array-form', 'model')
        ->withTools([arrayShimTool($ran)])
        ->withPrompt('clean up')
        ->asText();

    expect($ran)->toBe(1);
});
