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
use Tests\Fixtures\FixtureResponse;
use Throwable;

/** Requests of an app whose tools run through Concurrency, and what each tool saw. */
class PayloadTools
{
    public const KEY = 'made-up-provider-key';

    public const CALLED = 'The called tool of the fixture';

    public const OTHER = 'The other tool of the fixture';

    public const MODES = ['text', 'structured', 'stream'];

    /** The request runs. */
    public const RUNS = ['sequential neighbour', 'concurrent neighbour', 'object that holds the tool'];

    /** The called tool cannot be sent, so it runs in the process of the request. */
    public const STAYS = ['failure callback', 'error handling callback', 'approval condition', 'callback, and an object that holds the tool'];

    /** @var Tool[] */
    public array $tools = [];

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
            ->using(static fn (string $city): string => PayloadTools::saw(PayloadTools::CALLED, ['city' => $city]));
        $otherTool = (new Tool)->as($other)->for(self::OTHER)
            ->withStringParameter('query', 'Query', false)->withStringParameter('city', 'City', false)
            ->using(static fn (?string $query = null, ?string $city = null): string => PayloadTools::saw(PayloadTools::OTHER));

        match ($case) {
            'sequential neighbour' => $otherTool->using(self::holdsClosure())
                ->failed(static fn (): string => 'not asked')
                ->requiresApproval(self::condition(self::holdsClosure())),
            'concurrent neighbour' => $otherTool->concurrent(),
            'object that holds the tool' => (new self)->hold($calledTool),
            'failure callback' => $calledTool->failed(self::callback()),
            'error handling callback' => $calledTool->withErrorHandling(self::callback()),
            'approval condition' => $calledTool->requiresApproval(self::condition(self::holdsClosure())),
            'callback, and an object that holds the tool' => (new self)->hold($calledTool)->failed(self::callback()),
        };

        return [$calledTool, $otherTool];
    }

    /** Gives the tool a handler that uses this object, which holds the tool. */
    public function hold(Tool $tool): Tool
    {
        $this->tools[] = $tool;

        return $tool->using(fn (string $city): string => $this->held($city));
    }

    public function held(string $city): string
    {
        return self::saw(self::CALLED, ['city' => $city, 'holds' => count($this->tools)]);
    }

    /**
     * @param  Tool[]  $tools
     * @return array<string, string> the text of each result, by tool
     */
    public static function ask(string $mode, array $tools): array
    {
        config()->set('prism.providers.openai.api_key', self::KEY);
        FixtureResponse::fakeResponseSequence('v1/responses', match ($mode) {
            'text' => 'openai/generate-text-with-multiple-tools',
            'structured' => 'openai/structured-with-multiple-tools',
            'stream' => 'openai/stream-multi-tool-conversation-responses',
        });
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

    /**
     * Notes that the handler of a tool ran, also from another process.
     *
     * @param  array<string, mixed>  $more
     */
    public static function saw(string $tool, array $more = []): string
    {
        if (is_string($file = getenv('PAYLOAD_TOOLS_RAN'))) {
            file_put_contents($file, $tool.PHP_EOL, FILE_APPEND | LOCK_EX);
        }

        return json_encode([...$more, 'pid' => getmypid(), 'payload' => $_SERVER['LARAVEL_INVOKABLE_CLOSURE'] ?? null], JSON_THROW_ON_ERROR);
    }

    protected static function callback(): Closure
    {
        return static fn (Throwable $error): string => 'told: '.$error->getMessage();
    }

    /** True for a city no call of the fixtures names. */
    protected static function condition(object $held): Closure
    {
        return static fn (array $arguments): bool => $held->city === ($arguments['city'] ?? null);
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
                return PayloadTools::saw(PayloadTools::OTHER);
            }
        };
    }
}
