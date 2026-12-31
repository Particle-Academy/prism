<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Concurrency\SyncDriver;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Contracts\Queue\QueueableCollection;
use Illuminate\Contracts\Queue\QueueableEntity;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Factory;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon as LaravelCarbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Event;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Support\LoadedCode;
use Prism\Prism\Support\SentCode;
use Prism\Prism\Support\SentValues;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Concurrency\CityService;
use Tests\Fixtures\Concurrency\FarCityTool;
use Tests\Fixtures\Concurrency\ForecastTool;
use Tests\Fixtures\Concurrency\HandlerCases;
use Tests\Fixtures\Concurrency\Keeper;
use Tests\Fixtures\Concurrency\PayloadTools;
use Tests\Fixtures\Concurrency\RandomHandlers;
use Tests\Fixtures\Concurrency\RebuiltKeeper;
use Tests\Fixtures\Concurrency\WrittenHandlers;

class HandlerTestCaller
{
    use CallsTools {
        callTools as public;
    }
}

trait SerializesEachTask
{
    public int $tasks = 0;

    public function run(Closure|array $tasks, mixed $timeout = null): array
    {
        $this->tasks += count((array) $tasks);

        return array_map(fn (Closure $task): mixed => unserialize(serialize(new SerializableClosure($task)))(), (array) $tasks);
    }
}

class HandlerTestProcessDriver extends ProcessDriver
{
    use SerializesEachTask;
}

class HandlerTestDriver implements Driver
{
    use SerializesEachTask;

    public function defer(Closure|array $tasks): DeferredCallback
    {
        throw new LogicException('Not used.');
    }
}

function handlerTestDriver(string $kind): HandlerTestProcessDriver|HandlerTestDriver
{
    $driver = $kind === 'extends the process driver' ? new HandlerTestProcessDriver(new Factory) : new HandlerTestDriver;
    Concurrency::extend('of-the-app', fn (): HandlerTestProcessDriver|HandlerTestDriver => $driver);
    config()->set('concurrency.default', 'of-the-app');

    return $driver;
}

/** @param  list<string>  $arguments */
function handlerTestProbe(array $arguments): array
{
    $root = realpath(__DIR__.'/../..');
    $directory = $root.'/build/concurrent-tool-handler/'.bin2hex(random_bytes(12));
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $child) {
        mkdir($directory.'/'.$child, 0777, true);
    }
    $autoload = var_export($root.'/vendor/autoload.php', true);
    file_put_contents($directory.'/bootstrap/providers.php', '<?php return [];');
    file_put_contents($directory.'/bootstrap/app.php', '<?php require '.$autoload.'; Tests\\Fixtures\\Concurrency\\WrittenHandlers::declareNames(dirname(__DIR__)."/names.php"); return Illuminate\\Foundation\\Application::configure(basePath:dirname(__DIR__))->withExceptions()->withProviders([Prism\\Prism\\PrismServiceProvider::class])->create();');
    file_put_contents($directory.'/artisan', '<?php ini_set("display_errors", "stderr"); $app=require __DIR__."/bootstrap/app.php"; exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');
    try {
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Concurrency/handlers.php', $directory, ...$arguments], $directory, ['PAYLOAD_TOOLS_RAN' => $directory.'/ran.txt'], timeout: 120);
        $process->run();
        expect($process->getExitCode())->toBe(0, implode(' ', $arguments).PHP_EOL.$process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        $target = str_replace('\\', '/', realpath($directory));
        $parent = str_replace('\\', '/', realpath($root.'/build/concurrent-tool-handler')).'/';
        if (! str_starts_with($target, $parent) || preg_match('/\A[0-9a-f]{24}\z/D', basename($target)) !== 1) {
            throw new RuntimeException('Refusing cleanup outside the fixture directory.');
        }
        (new Filesystem)->deleteDirectory($target);
    }
}

/** @return Closure[] made outside of a test, as a test is a class without a file */
function closuresOnTheirOwnLines(): array
{
    $alone = fn (): string => 'a';
    $several = function (): string {
        static $times = 0;

        return 'a'.$times;
    };
    $capturesAlone = fn (): string => $alone();

    return [$alone, $several, $capturesAlone];
}

/** With files that have not changed since they were loaded. */
function arriveUnchanged(mixed ...$sent): bool
{
    return (new SentValues(new LoadedCode(time() + 60, false)))->arriveUnchanged($sent);
}

/** Whether the handler counts as the same when the serializer writes this text for it. */
function isExactAs(Closure $handler, string $sent): bool
{
    return (new SentCode)->isExact(new class($handler, $sent) extends ReflectionClosure
    {
        public function __construct(Closure $handler, private readonly string $sent)
        {
            parent::__construct($handler);
        }

        public function getCode(): string
        {
            return $this->sent;
        }
    });
}

class HandlerTestMagic
{
    /** @param  list<mixed>  $arguments */
    public function __call(string $name, array $arguments): string
    {
        return 'of the object';
    }

    /** @param  list<mixed>  $arguments */
    public static function __callStatic(string $name, array $arguments): string
    {
        return 'of the class';
    }

    public function handler(): Closure
    {
        return fn (): string => self::anything();
    }
}

class HandlerTestModel extends Model {}

class HandlerTestEntity implements QueueableEntity
{
    public function getQueueableId(): int
    {
        return 1;
    }

    public function getQueueableRelations(): array
    {
        return [];
    }

    public function getQueueableConnection(): ?string
    {
        return null;
    }
}

class HandlerTestEntities extends HandlerTestEntity implements QueueableCollection
{
    public function getQueueableClass(): string
    {
        return HandlerTestEntity::class;
    }

    public function getQueueableIds(): array
    {
        return [1];
    }
}

class HandlerTestJob
{
    use SerializesModels;
}

/** Handlers may be sent from this file, so it stays until this process ends. */
function handlerTestNames(): void
{
    static $file = null;

    if ($file === null) {
        $file = sys_get_temp_dir().'/handler-names-'.getmypid().'.php';
        @unlink($file);
        register_shutdown_function(fn (): bool => @unlink($file));
        WrittenHandlers::declareNames($file);
    }
}

beforeEach(function (): void {
    $this->ran = tempnam(sys_get_temp_dir(), 'ran');
    putenv('PAYLOAD_TOOLS_RAN='.$this->ran);
    handlerTestNames();
});

afterEach(function (): void {
    putenv('PAYLOAD_TOOLS_RAN');
    array_map(unlink(...), glob($this->ran.'*'));
});

it('runs a tool in this process unless its handler is known to arrive as it is', function (string $mode): void {
    $report = handlerTestProbe([$mode]);
    [$called, $other] = HandlerCases::names($mode);

    expect(array_keys($report['rows']))->toBe([...HandlerCases::here(), ...HandlerCases::THERE]);

    foreach ($report['rows'] as $case => $row) {
        expect($row['answers'])->toHaveKeys([$called, $other], $case)
            ->and($row['answers'][$called])->toStartWith('called ', $case)
            ->and($row['answers'][$other])->toStartWith('other ', $case)
            ->and($row['ran'])->toEqualCanonicalizing(array_values($row['answers']), $case);

        $here = $row['answers'][$called] === 'called '.$report['pid'];
        expect($here)->toBe(in_array($case, HandlerCases::here(), true), $case);
    }
})->with(PayloadTools::MODES);

it('runs the same handlers as the sync driver, however they are written', function (): void {
    $here = 0;

    for ($round = 0; $round < 150; $round++) {
        $driver = handlerTestDriver('serializes on its own');
        $random = new RandomHandlers($seed = random_int(0, 2 ** 31));
        $handlers = $random->load($this->ran.$round.'.php', 8);
        $began = $_SERVER['REQUEST_TIME'];
        // The file was written after this process began, and did not change since it was loaded.
        $_SERVER['REQUEST_TIME'] = time() + 60;

        try {
            $sync = $random->run('sync', $handlers);
            $sent = $random->run('of-the-app', $handlers);
        } finally {
            $_SERVER['REQUEST_TIME'] = $began;
        }

        expect($sent)->toBe($sync, "Seed {$seed}")
            ->and($sync['ran'])->toHaveCount(8);
        $here += 8 - $driver->tasks;
    }

    // Both ways were taken often.
    expect($here)->toBeGreaterThan(200)->toBeLessThan(1000);
});

it('runs the same handlers as the sync driver in real processes', function (): void {
    $report = handlerTestProbe(['random', (string) $seed = random_int(0, 2 ** 31)]);

    expect($report['process']['answers'])->toBe($report['sync']['answers'], "Seed {$seed}")
        ->and($report['process']['ran'])->toBe($report['sync']['ran'], "Seed {$seed}")
        ->and($report['sync']['here'])->toBe(8);
})->repeat(2);

it('sends a handler only when its code means the same in another process', function (): void {
    $report = handlerTestProbe(['written']);
    $here = array_diff(WrittenHandlers::here(), WrittenHandlers::NOT_BY_NAME);
    $cases = [...array_keys(WrittenHandlers::THERE), ...$here];

    expect($report['answers'])->toEqualCanonicalizing(array_fill_keys($cases, 'called'))
        ->and(array_keys($report['answers']))->toEqualCanonicalizing($cases)
        ->and($report['ran'])->toBe(array_fill(0, count($cases), 'called'))
        ->and(array_sum($report['here']))->toBe(count($here));
});

it('compares the code of a handler with the code that is sent', function (): void {
    foreach (WrittenHandlers::cases($this->ran.'.php') as $case => $handler) {
        expect(arriveUnchanged($handler))->toBe(! in_array($case, WrittenHandlers::here(), true), $case)
            ->and($handler())->toStartWith('called ', $case);
    }
});

it('takes only the same code for the code of a handler', function (string $sent, bool $isExact): void {
    $handler = fn (string $city = ''): string => strtoupper($city).PHP_EOL;

    expect(isExactAs($handler, $sent))->toBe($isExact);
})->with([
    'the same' => ["fn (string \$city = ''): string => strtoupper(\$city).PHP_EOL", true],
    'full names and other spaces' => ["fn(string \$city='') : string\n=> \\strtoupper(\$city) . \\PHP_EOL /* a */", true],
    'another text' => ["fn (string \$city = 'a'): string => strtoupper(\$city).PHP_EOL", false],
    'another variable' => ["fn (string \$city = ''): string => strtoupper(\$town).PHP_EOL", false],
    'another function' => ["fn (string \$city = ''): string => strtolower(\$city).PHP_EOL", false],
    'another constant' => ["fn (string \$city = ''): string => strtoupper(\$city).PHP_OS", false],
    'a function of a namespace' => ["fn (string \$city = ''): string => \\Far\\strtoupper(\$city).PHP_EOL", false],
    'another type' => ["fn (string \$city = ''): mixed => strtoupper(\$city).PHP_EOL", false],
    'more' => ["fn (string \$city = ''): string => strtoupper(\$city).PHP_EOL.PHP_EOL", false],
    'less' => ["fn (string \$city = ''): string => strtoupper(\$city)", false],
    'more behind it' => ["fn (string \$city = ''): string => strtoupper(\$city).PHP_EOL; exit", false],
    'static' => ["static fn (string \$city = ''): string => strtoupper(\$city).PHP_EOL", false],
    'nothing' => ['', false],
]);

it('takes only the same members for the members of a handler', function (string $written, string $other): void {
    $handler = static fn (ToolCall $call): array => [$call->name, $call?->arguments(), Provider::OpenAI, LoadedCode::ofThisProcess()];
    $sent = 'static fn (\Prism\Prism\ValueObjects\ToolCall $call): array => [$call->name, $call?->arguments(), \Prism\Prism\Enums\Provider::OpenAI, \Prism\Prism\Support\LoadedCode::ofThisProcess()]';

    expect(isExactAs($handler, $sent))->toBeTrue()
        ->and($sent)->toContain($written)
        ->and(isExactAs($handler, str_replace($written, $other, $sent)))->toBeFalse();
})->with([
    'property' => ['->name', '->id'],
    'method' => ['?->arguments', '?->result'],
    'constant' => ['::OpenAI', '::Groq'],
    'static method' => ['::ofThisProcess', '::ofAnother'],
]);

it('does so with every driver that may serialize', function (string $kind): void {
    foreach ([...HandlerCases::here(), ...HandlerCases::THERE] as $case) {
        $driver = handlerTestDriver($kind);
        Concurrency::forgetInstance('of-the-app');
        file_put_contents($this->ran, '');

        $results = (new HandlerTestCaller)->callTools(HandlerCases::tools('text', $case), [new ToolCall('one', 'weather', ['city' => 'Detroit'])]);

        expect($results)->toHaveCount(1, $case)
            ->and($results[0]->result)->toStartWith('called ', $case)
            ->and(file($this->ran))->toHaveCount(1, $case)
            ->and($driver->tasks)->toBe(in_array($case, HandlerCases::here(), true) ? 0 : 1, $case);
    }
})->with(['extends the process driver', 'serializes on its own']);

it('gives every tool to a driver of Laravel that calls the closure itself', function (): void {
    config()->set('concurrency.default', 'sync');
    Concurrency::spy()->shouldReceive('driver')->andReturn(new SyncDriver);
    Concurrency::shouldReceive('run')->once()->withArgs(fn (array $tasks): bool => count($tasks) === 1)
        ->andReturnUsing(fn (array $tasks): array => array_map(fn (Closure $task): mixed => $task(), $tasks));

    $results = (new HandlerTestCaller)->callTools(HandlerCases::tools('text', 'two handlers on one line'), [new ToolCall('one', 'weather', [])]);

    expect($results[0]->result)->toStartWith('called ');
});

it('treats a tool that runs in this process like a sequential one', function (): void {
    config()->set('prism.telemetry.enabled', true);
    $order = [];
    $tools = function (bool $concurrent) use (&$order): array {
        $order = [];
        $note = function (string $name) use (&$order): string {
            $order[] = $name;

            return $name;
        };
        [$first, $second] = [fn (string $x): string => $note('first '.$x), fn (string $x): string => $x === 'fail' ? throw new RuntimeException('no') : $note('second '.$x)];
        $make = fn (string $name, Closure $handler): Tool => (new Tool)->as($name)->for('Fixture')->withStringParameter('x', 'X')->using($handler);

        return [
            $make('first', $first)->concurrent($concurrent),
            $make('second', $second)->concurrent($concurrent),
            $make('sequential', fn (string $x): string => $note('sequential '.$x)),
        ];
    };
    $calls = [
        new ToolCall('a', 'sequential', ['x' => '1']),
        new ToolCall('b', 'second', ['x' => '2']),
        new ToolCall('c', 'nowhere', ['x' => '3']),
        new ToolCall('d', 'first', '{"x": '),
        new ToolCall('e', 'second', ['x' => 'fail']),
        new ToolCall('f', 'second', ['y' => '6']),
        new ToolCall('g', 'first', ['x' => '7']),
    ];
    $run = function (bool $concurrent) use (&$order, $tools, $calls): array {
        $events = [];
        Event::forget(ToolInvoked::class);
        Event::listen(ToolInvoked::class, function (ToolInvoked $event) use (&$events): void {
            $events[] = [$event->toolCallId, $event->failed, $event->failure, $event->context->toolIndex];
        });
        $context = Telemetry::start(TelemetryOperation::Text, 'openai', 'fixture');
        $results = (new HandlerTestCaller)->callTools($tools($concurrent), $calls);
        Telemetry::end($context);

        return [array_map(fn (ToolResult $result): string => json_encode($result->toArray(), JSON_THROW_ON_ERROR), $results), $events, $order];
    };

    $driver = handlerTestDriver('extends the process driver');
    $asConcurrent = $run(true);

    expect($driver->tasks)->toBe(0)
        ->and($asConcurrent)->toBe($run(false))
        ->and($asConcurrent[1])->toHaveCount(7)
        ->and($asConcurrent[2])->toBe(['sequential 1', 'second 2', 'first 7']);
});

it('knows that plain values and closures on lines of their own arrive', function (): void {
    [$alone, $several, $capturesAlone] = closuresOnTheirOwnLines();

    expect(arriveUnchanged('text', 1, 2.5, null, true, ['a' => [new stdClass, (object) ['b' => 'c']], 'd' => [$alone]]))->toBeTrue()
        ->and(arriveUnchanged($alone, $several, $capturesAlone, new Keeper('a'), collect([new Keeper]), (new Tool)->using($alone)))->toBeTrue()
        ->and(arriveUnchanged(Provider::OpenAI, new DateTime, new DateTimeImmutable, new LaravelCarbon, new Carbon, new CarbonImmutable))->toBeTrue()
        ->and(arriveUnchanged(array_fill(0, 9_000, 1)))->toBeTrue();
});

it('does not take a value for known when it cannot tell', function (Closure $make): void {
    expect(arriveUnchanged($make()))->toBeFalse()
        ->and(arriveUnchanged(['a' => new Keeper([$make()])]))->toBeFalse();
})->with([
    'closure beside another' => fn (): Closure => [fn (): string => 'a', fn (): string => 'b'][1],
    'closure in an object' => fn (): Keeper => new Keeper(closuresOnTheirOwnLines()[0]),
    'closure in a collection' => fn (): Collection => collect(closuresOnTheirOwnLines()),
    'closure that captures it' => function (): Closure {
        $two = [fn (): string => 'a', fn (): string => 'b'];

        return fn (): string => $two[0]();
    },
    'closure that is no code of a file' => fn (): Closure => eval('return fn (): string => "a";'),
    'function with a name' => fn (): Closure => closuresOnTheirOwnLines(...),
    'function of PHP' => fn (): Closure => strlen(...),
    'closure bound to an object of an unknown kind' => fn (): Closure => Closure::bind(fn (): mixed => $this, new RebuiltKeeper, null),
    'closure that may call an object it does not name' => fn (): Closure => (new HandlerTestMagic)->handler(),
    'wrapped closure' => fn (): SerializableClosure => new SerializableClosure(closuresOnTheirOwnLines()[0]),
    'tool with a function of PHP' => fn (): Tool => (new Tool)->using('strlen'),
    'tool with a method that is not there' => fn (): Tool => tap(new Tool, fn (Tool $tool): mixed => (fn (): array => $this->fn = ['No', 'method'])->call($tool)),
    'tool with a callback' => fn (): Tool => (new Tool)->using(closuresOnTheirOwnLines()[0])->failed(closuresOnTheirOwnLines()[1]),
    'model' => fn (): Model => new HandlerTestModel,
    'collection of models' => fn (): ModelCollection => new ModelCollection,
    'object that serializes models' => fn (): HandlerTestJob => new HandlerTestJob,
    'date with something of its own' => fn (): Carbon => (new Carbon)->settings(['macros' => ['name' => fn (): string => 'a']]),
    'date with a language of its own' => fn (): Carbon => (new Carbon)->locale('de'),
    'date in the first of two equal hours' => fn (): DateTime => (new DateTime('2025-10-26 00:30:00 UTC'))->setTimezone(new DateTimeZone('Europe/Berlin')),
    ...(PHP_VERSION_ID < 80400 ? ['date with seconds in its offset' => fn (): DateTime => new DateTime('2030-01-02 03:04:05 +01:02:03')] : []),
    'object of PHP' => fn (): ArrayObject => new ArrayObject,
    'object of PHP that says nothing about it' => fn (): SplFileInfo => new SplFileInfo('a'),
    'object that is sent by its key' => fn (): QueueableEntity => new HandlerTestEntity,
    'objects that are sent by their keys' => fn (): QueueableCollection => new HandlerTestEntities,
    'object that serializes itself in the old way' => function (): object {
        $file = tempnam(sys_get_temp_dir(), 'handler');
        $name = 'Old'.bin2hex(random_bytes(8));
        file_put_contents($file, '<?php class '.$name.' implements Serializable { public function serialize() { return ""; } public function unserialize($data) {} } return '.$name.'::class;');
        $class = @require $file;
        // The file stays until its time was read.
        register_shutdown_function(fn (): bool => @unlink($file));

        return new $class;
    },
    'exception' => fn (): Exception => new Exception,
    'object of a class without a name' => fn (): object => new class {},
    'resource' => fn (): mixed => STDERR,
    'many values' => fn (): array => array_fill(0, 10_001, 1),
    'value in itself' => function (): array {
        $loop = [];
        $loop[] = &$loop;

        return $loop;
    },
]);

it('does not know what arrives when captured values are changed on the way', function (): void {
    $before = Native::$transformUseVariables;

    try {
        SerializableClosure::transformUseVariablesUsing(fn (array $values): array => $values);
        expect(arriveUnchanged(1))->toBeFalse();
        (new QueueServiceProvider(app()))->register();
        expect(arriveUnchanged(1))->toBeTrue();
    } finally {
        Native::$transformUseVariables = $before;
    }
});

it('looks at the file of every class and handler', function (string $changed, Closure $make): void {
    $code = fn (string $changed): LoadedCode => new class($changed) extends LoadedCode
    {
        public function __construct(private readonly string $changed) {}

        public function isUnchanged(string $file): bool
        {
            return basename($file) !== $this->changed;
        }
    };

    expect((new SentValues($code('')))->arriveUnchanged($make()))->toBeTrue()
        ->and((new SentValues($code($changed)))->arriveUnchanged($make()))->toBeFalse();
})->with([
    'the class' => ['Keeper.php', fn (): Keeper => new Keeper],
    'its parent' => ['Tool.php', fn (): ForecastTool => new ForecastTool(new CityService)],
    'its trait' => ['HasProviderOptions.php', fn (): Tool => (new Tool)->using(closuresOnTheirOwnLines()[0])],
    'an enum' => ['Provider.php', fn (): Provider => Provider::OpenAI],
    'a closure' => ['ConcurrentToolHandlerTest.php', closuresOnTheirOwnLines(...)],
    'the class of a closure' => ['CityService.php', fn (): Closure => Closure::bind(closuresOnTheirOwnLines()[0], null, CityService::class)],
    'a handler by its name' => ['FarCityTool.php', fn (): Tool => (new Tool)->using(FarCityTool::class.'::answer')],
    'the code that is sent' => ['CallsTools.php', fn (): int => 1],
]);

it('trusts a file that changed before its code was loaded', function (bool $unchanged, ?int $began, array|false|null $cache, ?int $written = null): void {
    $file = $this->ran;
    $now = time();
    file_put_contents($file, '<?php');
    touch($file, $now + ($written ?? 0));
    [$since, $restarted, $revalidates] = $cache ?: [0, null, null];
    $code = new LoadedCode($began === null ? null : $now + $began, is_array($cache)
        ? ['since' => $now + $since, 'restarted' => $restarted === null ? 0 : $now + $restarted, 'revalidates' => $revalidates]
        : $cache);

    expect($code->isUnchanged($file))->toBe($unchanged)
        ->and($code->isUnchanged($file.'.gone'))->toBeFalse()
        ->and($code->isUnchanged('file://'.$file))->toBeFalse();
})->with([
    'without a cache, before the process' => [true, 30, false],
    'without a cache, after the process began' => [false, -30, false],
    'without a cache, copied with an older time' => [false, -30, false, -900],
    'without a cache, in a process of unknown age' => [false, null, false],
    'with a cache that says nothing' => [false, 30, null],
    'before the cache' => [true, 60, [30, null, null]],
    'before the cache, after the process began' => [false, -10, [30, null, null]],
    'after the cache, which never looks again' => [false, 60, [-30, null, null]],
    'after the cache, which was emptied since' => [true, 60, [-30, 30, null]],
    'after the cache, which looks again' => [true, 60, [-30, null, 2]],
    'after the cache, which has not looked again yet' => [false, 60, [-30, null, 90]],
    'after the cache, which cannot see it by the time' => [false, 60, [-30, null, 2], -900],
    'after the request began' => [false, -10, [-30, null, 2]],
    'before the cache, in a process of unknown age' => [true, null, [30, null, 2]],
    'after the cache, in a process of unknown age' => [false, null, [-30, 30, 2]],
]);

it('knows when the code of this process was loaded', function (): void {
    expect(LoadedCode::ofThisProcess()->isUnchanged((string) (new ReflectionClass(Tool::class))->getFileName()))->toBeTrue();
    file_put_contents($this->ran, '<?php');
    expect(LoadedCode::ofThisProcess()->isUnchanged($this->ran))->toBeFalse();
});

it('knows it with an opcode cache too', function (): void {
    $script = sprintf('require %s; $now = tempnam(sys_get_temp_dir(), "src"); $code = Prism\Prism\Support\LoadedCode::ofThisProcess(); echo json_encode([$code->isUnchanged(%s), $code->isUnchanged($now)]); unlink($now);', var_export(realpath(__DIR__.'/../../vendor/autoload.php'), true), var_export((new ReflectionClass(Tool::class))->getFileName(), true));
    $run = function (string ...$settings) use ($script): string {
        // Everything but deprecations: an old package may have some, and they would stand before the answer.
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED), '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', ...$settings, '-r', $script]);
        $process->run();

        return $process->getOutput();
    };

    expect($run('-d', 'opcache.file_cache='))->toBe('[true,false]')
        ->and($run('-d', 'opcache.file_cache=', '-d', 'opcache.validate_timestamps=0'))->toBe('[true,false]');

    if (extension_loaded('Zend OPcache')) {
        // Without the quotes PHP cuts the name of a folder at "~".
        expect($run('-d', 'opcache.file_cache="'.sys_get_temp_dir().'"'))->toBe('[false,false]');
    }
});
