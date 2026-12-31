<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Concurrency\PayloadTools;

ini_set('display_errors', 'stderr');
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('concurrency.default', 'process');
if (! Concurrency::driver() instanceof ProcessDriver) {
    throw new RuntimeException('Fixture requires real process concurrency.');
}
$rows = [];
foreach (PayloadTools::CASES as $case) {
    Http::swap(new Factory);
    try {
        $rows[$case] = ['results' => PayloadTools::ask($argv[2], $case), 'error' => null];
    } catch (Throwable $failure) {
        $rows[$case] = ['results' => [], 'error' => $failure::class.': '.$failure->getMessage()];
    }
}
echo json_encode(['pid' => getmypid(), 'rows' => $rows], JSON_THROW_ON_ERROR).PHP_EOL;
