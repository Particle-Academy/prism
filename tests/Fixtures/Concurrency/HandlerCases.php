<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use ArrayObject;
use Closure;
use Illuminate\Support\Carbon;
use Laravel\SerializableClosure\SerializableClosure;
use Prism\Prism\Tool;
use ReflectionClass;
use SplObjectStorage;
use SplQueue;

/** Two tools whose handlers are written in different ways. The model calls the first of names(). */
class HandlerCases
{
    /** Another process might not run the same handler, so the process of the request does. */
    public const HERE = [
        'two handlers on one line',
        'the other tool is sequential',
        'next handler on the last line',
        'captured closure',
        'closure in the object of the handler',
        'made on one line',
        'closure of a parent class',
        'closure of a parent class that uses self',
        'static closure of a parent class',
        'static method of a parent class',
        'method of a parent class that needs no object',
        'closure that calls a method of an object it does not name',
        'closure in an ArrayObject',
        'closure in a class like ArrayObject',
        'closure in a class like ArrayIterator',
        'closure in an SplObjectStorage',
        'closure in an SplQueue',
        'closure in an object that serializes itself',
        'method that asks for its name',
        'file changed after it was loaded',
        'callback for a failure',
        'condition for an approval',
    ];

    public const HERE_WITH_LAZY_OBJECTS = ['closure in a lazy ghost', 'closure in a lazy proxy'];

    /** Every handler is known to arrive as it is. */
    public const THERE = [
        'own lines',
        'made in a loop',
        'closure of a service',
        'method of a service',
        'method of a service as a closure',
        'tool class',
        'static method by name',
        'captured values',
    ];

    /** @return string[] */
    public static function here(): array
    {
        return PHP_VERSION_ID >= 80400 ? [...self::HERE, ...self::HERE_WITH_LAZY_OBJECTS] : self::HERE;
    }

    /** @return array{0: string, 1: string} the tool that is called, and the other one */
    public static function names(string $mode): array
    {
        return $mode === 'structured' ? ['search_games', 'get_weather'] : ['weather', 'search'];
    }

    /** @return Tool[] */
    public static function tools(string $mode, string $case): array
    {
        [$called, $other] = self::names($mode);

        switch ($case) {
            case 'two handlers on one line':
                return [self::tool($other)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('other')), self::tool($called)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('called'))];

            case 'the other tool is sequential':
                return [self::tool($other)->concurrent(false)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('other')), self::tool($called)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('called'))];

            case 'next handler on the last line':
                return [self::tool($called)->using(function (string $city = '', string $query = ''): string {
                    static $times = 0;

                    return HandlerCases::ran('called');
                }), self::tool($other)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('other'))];

            case 'made on one line':
                return [self::tool($other), ...array_map(fn (string $name): Tool => HandlerCases::tool($name)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('called')), [$called])];

            case 'own lines':
                $tools = [self::tool($other)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('other'))];
                $tools[] = self::tool($called)->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran('called'));

                return $tools;

            case 'made in a loop':
                $tools = [];
                foreach (['other' => self::tool($other), 'called' => self::tool($called)] as $name => $tool) {
                    $tools[] = $tool->using(fn (string $city = '', string $query = ''): string => HandlerCases::ran($name));
                }

                return $tools;

            case 'closure of a parent class':
                return [self::describe(new FarCityTool, $called), self::describe(new CityTool, $other)];

            case 'closure of a parent class that uses self':
                return [self::describe((new FarCityTool)->withSelf(), $called), self::describe((new CityTool)->withSelf(), $other)];

            case 'callback for a failure':
                return [self::tool($other), self::tool($called)->failed(self::callback(...))->using(self::handler('closure of a service'))];

            case 'condition for an approval':
                return [self::tool($other), self::tool($called)->requiresApproval(fn (array $arguments): bool => false)->using(self::handler('closure of a service'))];

            case 'tool class':
                return [self::describe(new ForecastTool(new CityService), $called), self::tool($other)];
        }

        return [self::tool($other), self::tool($called)->using(self::handler($case))];
    }

    public static function handler(string $case): callable
    {
        $kept = self::twoOnOneLine()[1];
        $wrapped = new SerializableClosure($kept);

        return match ($case) {
            'captured closure' => fn (string $city = '', string $query = ''): string => $kept($city),
            'closure in the object of the handler' => (new CityService(keeper: new Keeper($kept)))->keptHandler(),
            'static closure of a parent class' => FarCityTool::handlerOfThisClass(),
            'static method of a parent class' => FarCityTool::handler(...),
            'method of a parent class that needs no object' => (new FarCityTool)->method(...),
            'closure that calls a method of an object it does not name' => (new CityService)->selfHandler(),
            'closure in an ArrayObject' => self::handlerWith(new ArrayObject([$wrapped])),
            'closure in a class like ArrayObject' => self::handlerWith(self::keep(new ArrayKeeper, $wrapped)),
            'closure in a class like ArrayIterator' => self::handlerWith(self::keep(new IteratorKeeper, $wrapped)),
            'closure in an SplObjectStorage' => self::handlerWith(self::stored($wrapped)),
            'closure in an SplQueue' => self::handlerWith(self::queued($wrapped)),
            'closure in an object that serializes itself' => self::handlerWith(self::keep(new RebuiltKeeper, $wrapped)),
            'closure in a lazy ghost' => self::handlerWith((new ReflectionClass(Keeper::class))->newLazyGhost(static function (Keeper $keeper) use ($kept): void {
                $keeper->kept = $kept;
            })),
            'closure in a lazy proxy' => self::handlerWith((new ReflectionClass(Keeper::class))->newLazyProxy(static fn (): Keeper => new Keeper($kept))),
            'method that asks for its name' => CityTool::called(...),
            'file changed after it was loaded' => self::handlerOfChangedFile(),
            'closure of a service' => (new CityService)->handler(),
            'method of a service' => [new CityService, 'forecast'],
            'method of a service as a closure' => (new CityService)->forecast(...),
            'static method by name' => FarCityTool::class.'::handler',
            'captured values' => self::handlerWithValues(),
            default => static fn (): string => HandlerCases::ran('no such case'),
        };
    }

    /** @return Closure[] */
    public static function twoOnOneLine(): array
    {
        return [fn (string $city): string => HandlerCases::ran('other'), fn (string $city): string => HandlerCases::ran('called')];
    }

    public static function handlerWith(object $keeper): Closure
    {
        return static fn (string $city = '', string $query = ''): string => HandlerCases::open(match (true) {
            $keeper instanceof SplObjectStorage => iterator_to_array($keeper, false)[0],
            $keeper instanceof SplQueue, $keeper::class === ArrayObject::class => $keeper[0],
            default => $keeper->kept,
        })($city);
    }

    public static function open(mixed $kept): Closure
    {
        return $kept instanceof SerializableClosure ? $kept->getClosure() : $kept;
    }

    public static function tool(string $name): Tool
    {
        return self::describe(new Tool, $name)->using(static fn (string $city = '', string $query = ''): string => HandlerCases::ran('other'));
    }

    public static function callback(): string
    {
        return 'failed';
    }

    /** Notes which handler ran, and in which process. */
    public static function ran(string $handler): string
    {
        $note = $handler.' '.getmypid();
        file_put_contents((string) getenv('PAYLOAD_TOOLS_RAN'), $note.PHP_EOL, FILE_APPEND | LOCK_EX);

        return $note;
    }

    private static function describe(Tool $tool, string $name): Tool
    {
        return $tool->as($name)->for('A tool of the fixture')->concurrent()
            ->withStringParameter('city', 'City', false)->withStringParameter('query', 'Query', false);
    }

    private static function keep(ArrayKeeper|IteratorKeeper|RebuiltKeeper $keeper, mixed $kept): object
    {
        $keeper->kept = $kept;

        return $keeper;
    }

    private static function stored(object $kept): object
    {
        $storage = new SplObjectStorage;
        $storage->offsetSet($kept);

        return $storage;
    }

    private static function queued(object $kept): object
    {
        $queue = new SplQueue;
        $queue->push($kept);

        return $queue;
    }

    private static function handlerWithValues(): Closure
    {
        $date = Carbon::parse('2030-01-02 03:04:05', 'Europe/Berlin');
        $values = collect(['date' => $date, 'more' => (object) ['of' => [1, 2.5, true, null]]]);
        $times = 0;

        return function (string $city = '', string $query = '') use ($date, $values, &$times): string {
            $times++;

            return HandlerCases::ran($values['date']->eq($date) && $values['more']->of === [1, 2.5, true, null] ? 'called' : 'other');
        };
    }

    /** The file is written again with the same handlers in another order. */
    private static function handlerOfChangedFile(): Closure
    {
        $handlers = array_map(fn (string $name): string => sprintf("    '%s' => static fn (string %scity = ''): string => %s::ran('%s'),", $name, '$', self::class, $name), ['called', 'other']);
        $file = getenv('PAYLOAD_TOOLS_RAN').'.php';
        $write = fn (string ...$lines): int|false => file_put_contents($file, implode(PHP_EOL, ['<?php', 'return [', ...$lines, '];']));

        $write(...$handlers);
        $loaded = require $file;
        $write(...array_reverse($handlers));
        // Copying a file often keeps the time it was written.
        touch($file, 1_000_000_000);

        return $loaded['called'];
    }
}
