<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Concurrency;
use Laravel\SerializableClosure\SerializableClosure;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Concurrency\PayloadTools;

class PayloadTestCaller
{
    use CallsTools {
        callTools as public;
    }
}

/** Sends every call to the driver, also one that names no tool or a name used twice. */
class AllConcurrentPayloadTestCaller extends PayloadTestCaller
{
    protected function groupToolCallsByConcurrency(array $tools, array $toolCalls): array
    {
        return ['concurrent' => $toolCalls, 'sequential' => []];
    }
}

/** Takes the way of a closure to another process and back, without the process. */
class SerializingProcessDriver extends ProcessDriver
{
    /** @var array<int, string> */
    public array $payloads = [];

    /** @var array<int, bool> */
    public array $static = [];

    public function run(Closure|array $tasks, mixed $timeout = null): array
    {
        return array_map(function (Closure $task): mixed {
            $this->static[] = (new ReflectionFunction($task))->isStatic();
            $this->payloads[] = $payload = serialize(new SerializableClosure($task));

            return unserialize($payload)();
        }, (array) $tasks);
    }
}

function serializingProcessDriver(): SerializingProcessDriver
{
    $driver = new SerializingProcessDriver(new Factory);
    Concurrency::extend('serializing', fn (): SerializingProcessDriver => $driver);
    config()->set('concurrency.default', 'serializing');

    return $driver;
}

/** @return string the tool the payload carries, and no other */
function onlyToolOf(string $payload): string
{
    $carried = array_values(array_filter([PayloadTools::CALLED, PayloadTools::OTHER], fn (string $text): bool => str_contains($payload, $text)));

    expect($carried)->toHaveCount(1)
        ->and($payload)->not->toContain(PayloadTools::KEY)
        ->and($payload)->not->toContain('PendingRequest');

    return $carried[0];
}

it('sends the called tool to a real child process, or refuses before a handler runs', function (string $mode): void {
    $root = realpath(__DIR__.'/../..');
    $directory = $root.'/build/concurrent-tool-payload/'.bin2hex(random_bytes(12));
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $child) {
        mkdir($directory.'/'.$child, 0777, true);
    }
    $autoload = var_export($root.'/vendor/autoload.php', true);
    file_put_contents($directory.'/bootstrap/providers.php', '<?php return [];');
    file_put_contents($directory.'/bootstrap/app.php', '<?php require '.$autoload.'; return Illuminate\\Foundation\\Application::configure(basePath:dirname(__DIR__))->withExceptions()->withProviders([Prism\\Prism\\PrismServiceProvider::class])->create();');
    file_put_contents($directory.'/artisan', '<?php ini_set("display_errors", "stderr"); $app=require __DIR__."/bootstrap/app.php"; exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');
    try {
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Concurrency/payload.php', $directory, $mode], $directory, ['PAYLOAD_TOOLS_RAN' => $directory.'/ran.txt'], timeout: 120);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        [$called, $other] = PayloadTools::names($mode);

        expect(array_keys($report['rows']))->toBe([...PayloadTools::RUNS, ...PayloadTools::REFUSED]);

        // The structured answers call the other tool first, in a step of its own.
        foreach (PayloadTools::REFUSED as $case) {
            $row = $report['rows'][$case];
            expect($row['error'])->not->toBeNull($case)
                ->and($row['error'])->toBe($row['unsent'], $case)
                ->and($row['results'])->toBe([], $case)
                ->and($row['ran'])->toBe($mode === 'structured' ? [PayloadTools::OTHER] : [], $case)
                ->and($row['requests'])->toBe($mode === 'structured' ? 2 : 1, $case);
        }

        foreach (PayloadTools::RUNS as $case) {
            $row = $report['rows'][$case];
            expect($row['error'])->toBeNull($case)
                ->and($row['ran'])->toHaveCount(2, $case)
                ->and($row['ran'])->toContain(PayloadTools::CALLED)
                ->and($row['ran'])->toContain(PayloadTools::OTHER);

            $saw = json_decode((string) $row['results'][$called], true, flags: JSON_THROW_ON_ERROR);
            $sawOther = json_decode((string) $row['results'][$other], true, flags: JSON_THROW_ON_ERROR);
            expect($saw['pid'])->not->toBe($report['pid'], $case)
                ->and($saw['city'])->toBe('Detroit', $case);

            if ($case === 'object that holds the tool') {
                expect($saw['holds'])->toBe(1);
            } else {
                expect(onlyToolOf(base64_decode((string) $saw['payload'], true)))->toBe(PayloadTools::CALLED);
            }

            if ($case === 'concurrent neighbour') {
                expect($sawOther['pid'])->not->toBe($report['pid'])
                    ->and(onlyToolOf(base64_decode((string) $sawOther['payload'], true)))->toBe(PayloadTools::OTHER);
            } else {
                expect($sawOther['pid'])->toBe($report['pid'], $case);
            }
        }
    } finally {
        $target = str_replace('\\', '/', realpath($directory));
        $parent = str_replace('\\', '/', realpath($root.'/build/concurrent-tool-payload')).'/';
        if (! str_starts_with($target, $parent) || preg_match('/\A[0-9a-f]{24}\z/D', basename($target)) !== 1) {
            throw new RuntimeException('Refusing cleanup outside the fixture directory.');
        }
        (new Filesystem)->deleteDirectory($target);
    }
})->with(PayloadTools::MODES);

it('serializes a static closure with the called tool only', function (string $mode, string $case): void {
    $driver = serializingProcessDriver();

    $results = PayloadTools::ask($mode, PayloadTools::tools($mode, $case));

    expect($results)->toHaveKeys(PayloadTools::names($mode))
        ->and($driver->payloads)->not->toBeEmpty()
        ->and(array_unique($driver->static))->toBe([true]);

    $carried = array_values(array_unique(array_map(onlyToolOf(...), $driver->payloads)));
    sort($carried);
    expect($carried)->toBe($case === 'concurrent neighbour' ? [PayloadTools::CALLED, PayloadTools::OTHER] : [PayloadTools::CALLED]);
})->with(PayloadTools::MODES)->with(PayloadTools::RUNS);

it('leaves the tools of the app as they are over two steps', function (): void {
    $ran = 0;
    $condition = fn (): bool => false;
    $callback = fn (Throwable $error): string => 'told: '.$error->getMessage();
    $handler = function () use (&$ran): string {
        $ran++;

        throw new RuntimeException('no');
    };
    $tool = (new Tool)->as('probe')->for('Fails')->concurrent()->using($handler)->requiresApproval($condition)->failed($callback);
    $sees = fn (): array => (fn (): array => [$this->fn, $this->requiresApproval, $this->failedHandler])->call($tool);
    $caller = new PayloadTestCaller;

    serializingProcessDriver();
    foreach (['first', 'second'] as $step) {
        $refused = null;
        try {
            $caller->callTools([$tool], [new ToolCall($step, 'probe', [])]);
        } catch (Throwable $error) {
            $refused = $error;
        }

        expect($refused)->toBeInstanceOf(Throwable::class)
            ->and($ran)->toBe(0)
            ->and($sees())->toBe([$handler, $condition, $callback]);
    }

    config()->set('concurrency.default', 'sync');
    foreach (['third', 'fourth'] as $step) {
        expect($caller->callTools([$tool], [new ToolCall($step, 'probe', [])])[0]->result)->toBe('told: no')
            ->and($sees())->toBe([$handler, $condition, $callback]);
    }
    expect($ran)->toBe(2);
});

it('gives the same answers for a name without a tool and a name used twice', function (string $driver): void {
    $driver === 'sync' ? config()->set('concurrency.default', 'sync') : serializingProcessDriver();
    $ran = static fn (): string => 'ran';
    $tools = array_map(
        fn (string $name): Tool => (new Tool)->as($name)->for('Answers')->concurrent()->using($ran),
        ['once', 'twice', 'twice'],
    );
    $calls = [new ToolCall('a', 'nowhere', []), new ToolCall('b', 'once', []), new ToolCall('c', 'twice', [])];

    $answers = fn (PayloadTestCaller $caller): array => array_map(
        fn (ToolResult $result): array => [$result->toolCallId, $result->result],
        $caller->callTools($tools, $calls),
    );

    expect($answers(new AllConcurrentPayloadTestCaller))->toBe($answers(new PayloadTestCaller))
        ->and($answers(new PayloadTestCaller)[1])->toBe(['b', 'ran'])
        ->and($answers(new PayloadTestCaller)[0][1])->toContain('nowhere')
        ->and($answers(new PayloadTestCaller)[2][1])->toContain('twice');
})->with(['sync', 'serializing']);
