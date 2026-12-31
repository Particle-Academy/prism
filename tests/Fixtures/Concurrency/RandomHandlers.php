<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Illuminate\Support\Facades\Concurrency;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Handlers written in random ways, several of them on one line. */
class RandomHandlers
{
    use CallsTools;

    /** A tilde is a space or a new line. */
    private const CLOSURES = [
        "fn (string \$city = ''): string => HandlerCases::ran('@name')",
        "static fn (string \$city = ''): string => HandlerCases::ran('@name')",
        "function (string \$city = ''): string {~ static \$times = 0;~ return HandlerCases::ran('@name'); }",
        "function (string \$city = ''): string {~ return (fn (): string => HandlerCases::ran('@name'))();~ }",
        "fn (string \$city = '', string \$name = @constant): string => HandlerCases::ran('@name '.\$name)",
        "static fn (string \$city = ''): string => HandlerCases::ran('@name '.@value.@value)",
        "function (string \$city = ''): string {~ \$value = @value;~ return HandlerCases::ran('@name '.\$value); }",
        "function (string \$city = '', object \$of = new HandlerNamed()): string {~ return HandlerCases::ran('@name '.\$of->name()); }",
        "function (string \$city = '', ?HandlerNamed \$of = new HandlerNamed): string {~ return HandlerCases::ran('@name '.\$of->name()); }",
        '(new @class)->method(...)',
        '@class::handler(...)',
        '@class::handlerOfThisClass()',
        '@class::called(...)',
        '(new CityService)->handler()',
        '(new CityService)->selfHandler()',
        'Methods::plain(...)',
        'Methods::reversed(...)',
        'Methods::written(...)',
        'Methods::open()',
        '(new Methods)->bound(...)',
        '(new Methods)->inner()',
        // PHP 8.2 cannot give an argument by its name to a closure of __call().
        ...(PHP_VERSION_ID < 80300 ? [] : ['(new Methods)->anything(...)']),
    ];

    /** What a name says depends on the namespace. */
    private const CONSTANTS = [
        'HANDLER_NAME', 'namespace\HANDLER_NAME', '\HANDLER_NAME', 'DISTANT_NAME', 'Far\FAR_NAME',
        'HandlerNamed::NAME', 'namespace\HandlerNamed::NAME', '\HandlerNamed::NAME', 'Distant::NAME', 'Far\FarNamed::NAME',
        'Distant::class', '__NAMESPACE__', '__CLASS__', 'PHP_OS',
    ];

    private const VALUES = [
        ...self::CONSTANTS,
        'handler_name()', 'namespace\handler_name()', '\handler_name()', '\Written\handler_name()', 'distant_name()', 'grouped_name()', 'Far\far_name()',
        '(new HandlerNamed)->name()', '__LINE__', "strtoupper('a')", "(true ? 'a' : HANDLER_NAME)",
    ];

    private const NAMED = ["[@class::class, 'handler']", "[new @class, 'method']", "[new CityService, 'forecast']", "[Methods::class, 'plain']"];

    private const HOLDERS = [
        "(function () {~ \$kept = @closure;~ return fn (string \$city = ''): string => \$kept(\$city); })()",
        "(function () {~ \$kept = ['a' => [@closure]];~ return fn (string \$city = ''): string => \$kept['a'][0](\$city); })()",
        'HandlerCases::handlerWith(new Keeper(~@closure))',
        'HandlerCases::handlerWith(new \ArrayObject([~new SerializableClosure(@closure)]))',
        '(new CityService(keeper: new Keeper(@closure)))->keptHandler()',
        'match (true) {~ default => @closure~ }',
        'match (true) {~ default => @closure,~ }',
        '(true ?~ @closure~ : null)',
        '[~@closure][0]',
    ];

    private readonly Randomizer $random;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /** @return array<string, callable> */
    public function load(string $file, int $count): array
    {
        $handlers = [];

        for ($i = 0; $i < $count; $i++) {
            $handlers["tool{$i}"] = $this->handler("tool{$i}");
        }

        return WrittenHandlers::load($file, $handlers, $this->random->getInt(0, 3), $this->space(...));
    }

    /**
     * @param  array<string, callable>  $handlers
     * @return array{answers: array<string, string>, ran: list<string>, here: int} which handler and class ran for each tool, how often, and how many of them in this process
     */
    public function run(string $driver, array $handlers): array
    {
        config()->set('concurrency.default', $driver);
        Concurrency::forgetInstance($driver);
        $log = (string) getenv('PAYLOAD_TOOLS_RAN');
        file_put_contents($log, '');
        $tools = $calls = $answers = [];

        foreach ($handlers as $name => $handler) {
            $tools[] = (new Tool)->as($name)->for('A tool of the fixture')->withStringParameter('city', 'City', false)->concurrent()->using($handler);
            $calls[] = new ToolCall($name, $name, ['city' => 'Detroit']);
        }

        foreach ($this->callTools($tools, $calls) as $result) {
            $answers[$result->toolName] = $this->withoutProcess((string) $result->result);
        }

        $ran = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        $here = count(array_filter($ran, fn (string $line): bool => str_ends_with($line, ' '.getmypid())));
        $ran = array_map($this->withoutProcess(...), $ran);
        sort($ran);

        return ['answers' => $answers, 'ran' => $ran, 'here' => $here];
    }

    private function withoutProcess(string $line): string
    {
        return (string) preg_replace('/ \d+$/', '', $line);
    }

    private function handler(string $name): string
    {
        if ($this->random->getInt(0, 9) === 0) {
            return $this->written(self::NAMED, $name);
        }

        $closure = $this->written(self::CLOSURES, $name);

        for ($held = $this->random->getInt(-2, 2); $held > 0; $held--) {
            $closure = str_replace('@closure', $closure, $this->written(self::HOLDERS, $name));
        }

        return $closure;
    }

    /** @param  list<string>  $ways */
    private function written(array $ways, string $name): string
    {
        return (string) preg_replace_callback('/@(?:name|class|constant|value)|~/', fn (array $place): string => match ($place[0]) {
            '@name' => $name,
            '@class' => $this->one(['CityTool', 'FarCityTool']),
            '@constant' => $this->one(self::CONSTANTS),
            '@value' => $this->one(self::VALUES),
            default => $this->space(),
        }, $this->one($ways));
    }

    /** @param  list<string>  $of */
    private function one(array $of): string
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }

    private function space(): string
    {
        return $this->random->getInt(0, 2) === 0 ? ' ' : "\n";
    }
}
