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

    private const CLOSURES = [
        "fn (string \$city = ''): string => HandlerCases::ran('NAME')",
        "static fn (string \$city = ''): string => HandlerCases::ran('NAME')",
        "function (string \$city = ''): string {| static \$times = 0;| return HandlerCases::ran('NAME'); }",
        "function (string \$city = ''): string {| return (fn (): string => HandlerCases::ran('NAME'))();| }",
        '(new CLASS)->method(...)',
        'CLASS::handler(...)',
        'CLASS::handlerOfThisClass()',
        'CLASS::called(...)',
        '(new CityService)->handler()',
        '(new CityService)->selfHandler()',
    ];

    private const NAMED = ["[CLASS::class, 'handler']", "[new CLASS, 'method']", "[new CityService, 'forecast']"];

    private const HOLDERS = [
        "(function () {| \$kept = CLOSURE;| return fn (string \$city = ''): string => \$kept(\$city); })()",
        "(function () {| \$kept = ['a' => [CLOSURE]];| return fn (string \$city = ''): string => \$kept['a'][0](\$city); })()",
        'HandlerCases::handlerWith(new Keeper(|CLOSURE))',
        'HandlerCases::handlerWith(new \ArrayObject([|new SerializableClosure(CLOSURE)]))',
        '(new CityService(keeper: new Keeper(CLOSURE)))->keptHandler()',
    ];

    private readonly Randomizer $random;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /** @return array<string, callable> */
    public function load(string $file, int $count): array
    {
        $source = '<?php namespace Tests\Fixtures\Concurrency; use Laravel\SerializableClosure\SerializableClosure; return [';

        for ($i = 0; $i < $count; $i++) {
            $source .= $this->space()."'tool{$i}' => ".$this->handler("tool{$i}").',';
        }

        file_put_contents($file, $source.PHP_EOL.'];');

        return require $file;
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
            $closure = str_replace('CLOSURE', $closure, $this->written(self::HOLDERS, $name));
        }

        return $closure;
    }

    /** @param  list<string>  $ways */
    private function written(array $ways, string $name): string
    {
        $way = str_replace(['NAME', 'CLASS'], [$name, ['CityTool', 'FarCityTool'][$this->random->getInt(0, 1)]], $ways[$this->random->getInt(0, count($ways) - 1)]);

        return (string) preg_replace_callback('/[|]/', $this->space(...), $way);
    }

    private function space(): string
    {
        return $this->random->getInt(0, 2) === 0 ? ' ' : PHP_EOL;
    }
}
