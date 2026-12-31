<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Concurrency\SyncDriver;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Factory;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Event;
use Laravel\SerializableClosure\SerializableClosure;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Support\SentClosures;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Concurrency\HandlerLines;
use Tests\Fixtures\Concurrency\PayloadTools;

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

function identifiable(mixed $sent): bool
{
    return (new SentClosures)->identifiable($sent);
}

beforeEach(function (): void {
    $this->ran = tempnam(sys_get_temp_dir(), 'ran');
    putenv('PAYLOAD_TOOLS_RAN='.$this->ran);
});

afterEach(function (): void {
    putenv('PAYLOAD_TOOLS_RAN');
    unlink($this->ran);
});

it('runs a tool in this process when its handler cannot be identified by line', function (string $mode): void {
    $root = realpath(__DIR__.'/../..');
    $directory = $root.'/build/concurrent-tool-handler/'.bin2hex(random_bytes(12));
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $child) {
        mkdir($directory.'/'.$child, 0777, true);
    }
    $autoload = var_export($root.'/vendor/autoload.php', true);
    file_put_contents($directory.'/bootstrap/providers.php', '<?php return [];');
    file_put_contents($directory.'/bootstrap/app.php', '<?php require '.$autoload.'; return Illuminate\\Foundation\\Application::configure(basePath:dirname(__DIR__))->withExceptions()->withProviders([Prism\\Prism\\PrismServiceProvider::class])->create();');
    file_put_contents($directory.'/artisan', '<?php ini_set("display_errors", "stderr"); $app=require __DIR__."/bootstrap/app.php"; exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');
    try {
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Concurrency/handlers.php', $directory, $mode], $directory, ['PAYLOAD_TOOLS_RAN' => $directory.'/ran.txt'], timeout: 120);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $called = HandlerLines::names($mode)[0];

        expect(array_keys($report['rows']))->toBe([...HandlerLines::HERE, ...HandlerLines::THERE]);

        foreach ($report['rows'] as $case => $row) {
            expect($row['ran'])->toHaveCount(1, $case)
                ->and($row['ran'][0])->toStartWith('called ', $case)
                ->and($row['answers'])->toBe([$called => $row['ran'][0]], $case);

            $here = $row['ran'][0] === 'called '.$report['pid'];
            expect($here)->toBe(in_array($case, HandlerLines::HERE, true), $case);
        }
    } finally {
        $target = str_replace('\\', '/', realpath($directory));
        $parent = str_replace('\\', '/', realpath($root.'/build/concurrent-tool-handler')).'/';
        if (! str_starts_with($target, $parent) || preg_match('/\A[0-9a-f]{24}\z/D', basename($target)) !== 1) {
            throw new RuntimeException('Refusing cleanup outside the fixture directory.');
        }
        (new Filesystem)->deleteDirectory($target);
    }
})->with(PayloadTools::MODES);

it('does so with every driver that may serialize', function (string $kind): void {
    foreach ([...HandlerLines::HERE, ...HandlerLines::THERE] as $case) {
        $driver = handlerTestDriver($kind);
        Concurrency::forgetInstance('of-the-app');
        file_put_contents($this->ran, '');

        $results = (new HandlerTestCaller)->callTools(HandlerLines::tools('text', $case), [new ToolCall('one', 'weather', ['city' => 'Detroit'])]);

        expect($results)->toHaveCount(1, $case)
            ->and($results[0]->result)->toStartWith('called ', $case)
            ->and(file($this->ran))->toHaveCount(1, $case)
            ->and($driver->tasks)->toBe(in_array($case, HandlerLines::HERE, true) ? 0 : 1, $case);
    }
})->with(['extends the process driver', 'serializes on its own']);

it('gives every tool to a driver of Laravel that calls the closure itself', function (): void {
    config()->set('concurrency.default', 'sync');
    Concurrency::spy()->shouldReceive('driver')->andReturn(new SyncDriver);
    Concurrency::shouldReceive('run')->once()->withArgs(fn (array $tasks): bool => count($tasks) === 1)
        ->andReturnUsing(fn (array $tasks): array => array_map(fn (Closure $task): mixed => $task(), $tasks));

    $results = (new HandlerTestCaller)->callTools(HandlerLines::tools('text', 'two handlers on one line'), [new ToolCall('one', 'weather', [])]);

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

it('identifies a closure only by lines it has to itself', function (): void {
    $alone = fn (): string => 'a';
    $several = function (): string {
        static $times = 0;

        return 'a'.$times;
    };
    $holdsAlone = new ArrayObject([$alone]);
    [$one, $two] = [fn (): string => 'a', fn (): string => 'b'];
    $capturesAlone = fn (): string => $alone();
    $capturesOne = fn (): string => $one();
    $loop = [];
    $loop[] = &$loop;
    $evaluated = eval('return fn (): string => "a";');

    expect(identifiable([$alone, $several, $holdsAlone, $capturesAlone, 'text', 1, null, (object) ['a' => $alone]]))->toBeTrue()
        ->and(identifiable($one))->toBeFalse()
        ->and(identifiable($two))->toBeFalse()
        ->and(identifiable($capturesOne))->toBeFalse()
        ->and(identifiable((object) ['a' => ['b' => $one]]))->toBeFalse()
        ->and(identifiable(new SerializableClosure($one)))->toBeFalse()
        ->and(identifiable($evaluated))->toBeFalse()
        ->and(identifiable(strlen(...)))->toBeFalse()
        ->and(identifiable($loop))->toBeFalse();
});

it('does not identify a closure of a file that changed or is gone', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'src');
    file_put_contents($file, '<?php return fn (): string => "a";');
    $closure = require $file;
    touch($file, 1);

    expect(identifiable($closure))->toBeFalse();

    unlink($file);

    expect(identifiable($closure))->toBeFalse();
});
