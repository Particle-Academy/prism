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

it('sends only the called tool to a real child process', function (string $mode): void {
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
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Concurrency/payload.php', $directory, $mode], $directory, timeout: 120);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        [$called, $other] = PayloadTools::names($mode);

        expect(array_map(fn (array $row): ?string => $row['error'], $report['rows']))
            ->toBe(array_fill_keys(PayloadTools::CASES, null));

        foreach ($report['rows'] as $case => $row) {
            $saw = json_decode((string) $row['results'][$called], true, flags: JSON_THROW_ON_ERROR);
            expect($saw['pid'])->not->toBe($report['pid'], $case)
                ->and(onlyToolOf(base64_decode((string) $saw['payload'], true)))->toBe(PayloadTools::CALLED);

            if ($case === 'failure callback') {
                expect($saw['error'])->toBe(RuntimeException::class)
                    ->and($saw['message'])->toBe('the message of the tool')
                    ->and($saw['arguments'])->toBe(['city' => 'Detroit']);
            } else {
                expect($saw['city'])->toBe('Detroit', $case);
            }

            $sawOther = json_decode((string) $row['results'][$other], true, flags: JSON_THROW_ON_ERROR);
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

    $results = PayloadTools::ask($mode, $case);

    expect($results)->toHaveKeys(PayloadTools::names($mode))
        ->and($driver->payloads)->not->toBeEmpty()
        ->and(array_unique($driver->static))->toBe([true]);

    $carried = array_values(array_unique(array_map(onlyToolOf(...), $driver->payloads)));
    sort($carried);
    expect($carried)->toBe($case === 'concurrent neighbour' ? [PayloadTools::CALLED, PayloadTools::OTHER] : [PayloadTools::CALLED]);
})->with(PayloadTools::MODES)->with(PayloadTools::CASES);

it('leaves the tools of the app as they are', function (): void {
    serializingProcessDriver();
    $handler = static fn (Throwable $error): string => 'told: '.$error->getMessage();
    $tool = (new Tool)->as('probe')->for('Fails')->concurrent()->requiresApproval(static fn (): bool => false)
        ->using(static fn (): string => throw new RuntimeException('no'))->failed($handler);

    $results = (new PayloadTestCaller)->callTools([$tool], [new ToolCall('one', 'probe', []), new ToolCall('two', 'probe', [])]);

    expect(array_map(fn (ToolResult $result): string => (string) $result->result, $results))->toBe(['told: no', 'told: no'])
        ->and($tool->failedHandler())->toBe($handler)
        ->and($tool->needsApproval())->toBeFalse();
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
