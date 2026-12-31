<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Laravel\SerializableClosure\SerializableClosure;
use Tests\Fixtures\Concurrency\PayloadTools;

ini_set('display_errors', 'stderr');
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('concurrency.default', 'process');
if (! Concurrency::driver() instanceof ProcessDriver) {
    throw new RuntimeException('Fixture requires real process concurrency.');
}
$rows = [];
foreach ([...PayloadTools::RUNS, ...PayloadTools::REFUSED] as $case) {
    Http::swap(new Factory);
    $ran = getenv('PAYLOAD_TOOLS_RAN');
    file_put_contents($ran, '');
    $tools = PayloadTools::tools($argv[2], $case);
    $unsent = null;
    try {
        serialize(new SerializableClosure(static fn (): array => $tools));
    } catch (Throwable $failure) {
        $unsent = $failure::class;
    }
    $row = ['results' => [], 'error' => null];
    try {
        $row['results'] = PayloadTools::ask($argv[2], $tools);
    } catch (Throwable $failure) {
        $row['error'] = $failure::class;
    }
    $rows[$case] = [...$row, 'unsent' => $unsent, 'ran' => file($ran, FILE_IGNORE_NEW_LINES), 'requests' => Http::recorded()->count()];
}
echo json_encode(['pid' => getmypid(), 'rows' => $rows], JSON_THROW_ON_ERROR).PHP_EOL;
