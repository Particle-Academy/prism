<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Closure;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolResult;
use RuntimeException;
use Tests\Fixtures\FixtureResponse;
use Throwable;

/** Requests of an app whose tools run through Concurrency, and what each tool saw. */
class PayloadTools
{
    public const KEY = 'made-up-provider-key';

    public const CALLED = 'The called tool of the fixture';

    public const OTHER = 'The other tool of the fixture';

    public const MODES = ['text', 'structured', 'stream'];

    public const CASES = ['sequential neighbour', 'concurrent neighbour', 'failure callback', 'approval condition'];

    /** @return array{0: string, 1: string} */
    public static function names(string $mode): array
    {
        return $mode === 'structured' ? ['get_weather', 'search_games'] : ['weather', 'search'];
    }

    /** @return Tool[] */
    public static function tools(string $mode, string $case): array
    {
        [$called, $other] = self::names($mode);
        $calledTool = (new Tool)->as($called)->for(self::CALLED)->withStringParameter('city', 'City')->concurrent()
            ->using(static fn (string $city): string => PayloadTools::saw(['city' => $city]));
        $otherTool = (new Tool)->as($other)->for(self::OTHER)
            ->withStringParameter('query', 'Query', false)->withStringParameter('city', 'City', false)
            ->using(static fn (?string $query = null, ?string $city = null): string => PayloadTools::saw([]));

        match ($case) {
            'sequential neighbour' => $otherTool->using(self::holdsClosure())->failed(static fn (): string => 'not asked'),
            'concurrent neighbour' => $otherTool->concurrent(),
            'failure callback' => $calledTool
                ->using(static fn (string $city): string => throw new RuntimeException('the message of the tool'))
                ->failed(static fn (Throwable $error, array $arguments): string => PayloadTools::saw([
                    'error' => $error::class, 'message' => $error->getMessage(), 'arguments' => $arguments,
                ])),
            'approval condition' => $calledTool->requiresApproval(self::condition(self::holdsClosure())),
        };

        return [$calledTool, $otherTool];
    }

    /** @return array<string, string> the text of each result, by tool */
    public static function ask(string $mode, string $case): array
    {
        config()->set('prism.providers.openai.api_key', self::KEY);
        FixtureResponse::fakeResponseSequence('v1/responses', match ($mode) {
            'text' => 'openai/generate-text-with-multiple-tools',
            'structured' => 'openai/structured-with-multiple-tools',
            'stream' => 'openai/stream-multi-tool-conversation-responses',
        });
        $tools = self::tools($mode, $case);
        $ofSteps = fn (iterable $steps): array => collect($steps)->flatMap(fn (object $step): array => $step->toolResults)->all();
        $results = match ($mode) {
            'text' => $ofSteps(Prism::text()->using('openai', 'fixture')->withTools($tools)->withMaxSteps(5)
                ->withPrompt('Use the tools')->asText()->steps),
            'structured' => $ofSteps(Prism::structured()->using('openai', 'fixture')->withTools($tools)->withMaxSteps(5)
                ->withSchema(new ObjectSchema('game_analysis', 'Analysis', [new StringSchema('game_time', 'Time')], ['game_time']))
                ->withPrompt('Use the tools')->asStructured()->steps),
            'stream' => array_map(
                fn (ToolResultEvent $event): ToolResult => $event->toolResult,
                array_values(array_filter(
                    iterator_to_array(Prism::text()->using('openai', 'fixture')->withTools($tools)->withMaxSteps(5)
                        ->withPrompt('Use the tools')->asStream(), false),
                    fn (object $event): bool => $event instanceof ToolResultEvent,
                )),
            ),
        };

        return array_column(array_map(fn (ToolResult $result): array => [$result->toolName, $result->result], $results), 1, 0);
    }

    /** @param array<string, mixed> $more */
    public static function saw(array $more): string
    {
        return json_encode([...$more, 'pid' => getmypid(), 'payload' => $_SERVER['LARAVEL_INVOKABLE_CLOSURE'] ?? null], JSON_THROW_ON_ERROR);
    }

    /** True for a city no call of the fixtures names. */
    protected static function condition(object $held): Closure
    {
        return static fn (array $arguments): bool => $held->city === $arguments['city'];
    }

    /** An object that cannot be serialized. */
    protected static function holdsClosure(): object
    {
        return new class
        {
            public string $city = 'a city that needs approval';

            public Closure $closure;

            public function __construct()
            {
                $this->closure = static fn (): string => 'held';
            }

            public function __invoke(mixed ...$arguments): string
            {
                return PayloadTools::saw([]);
            }
        };
    }
}
