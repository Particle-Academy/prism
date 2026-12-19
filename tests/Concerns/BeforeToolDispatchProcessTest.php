<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

it('asks the hook in the parent and never sends it to a child process', function (): void {
    $root = realpath(__DIR__.'/../..');
    $directory = $root.'/build/tool-dispatch-hook/'.bin2hex(random_bytes(12));
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $child) {
        mkdir($directory.'/'.$child, 0777, true);
    }
    $autoload = var_export($root.'/vendor/autoload.php', true);
    file_put_contents($directory.'/bootstrap/providers.php', '<?php return [];');
    file_put_contents($directory.'/bootstrap/app.php', '<?php require '.$autoload.'; return Illuminate\\Foundation\\Application::configure(basePath:dirname(__DIR__))->withExceptions()->withProviders([Prism\\Prism\\PrismServiceProvider::class])->create();');
    file_put_contents($directory.'/artisan', '<?php ini_set("display_errors", "stderr"); $app=require __DIR__."/bootstrap/app.php"; exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');

    try {
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Concurrency/hook-probe.php', $directory], $directory, timeout: 180);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());

        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        expect(array_column($report['seen'], 'id'))->toBe(['t1', 't2', 't1', 't2'])
            ->and(array_unique(array_column($report['seen'], 'pid')))->toBe([$report['pid']])
            ->and(array_column($report['seen'], 'concurrent'))->toBe([true, true, true, true])
            ->and($report['results']['t2'])->toBe('beta refused');

        $alpha = json_decode((string) $report['results']['t1'], true, flags: JSON_THROW_ON_ERROR);
        expect($alpha['tool'])->toBe('alpha')
            ->and($alpha['pid'])->not->toBe($report['pid']);
    } finally {
        $target = str_replace('\\', '/', realpath($directory));
        $parent = str_replace('\\', '/', realpath($root.'/build/tool-dispatch-hook')).'/';
        if (! str_starts_with($target, $parent) || preg_match('/\A[0-9a-f]{24}\z/D', basename($target)) !== 1) {
            throw new RuntimeException('Refusing cleanup outside the fixture directory.');
        }
        (new Filesystem)->deleteDirectory($target);
    }
});
