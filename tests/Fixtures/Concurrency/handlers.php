<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Concurrency\HandlerLines;
use Tests\Fixtures\Concurrency\PayloadTools;

ini_set('display_errors', 'stderr');
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('concurrency.default', 'process');
if (! Concurrency::driver() instanceof ProcessDriver) {
    throw new RuntimeException('Fixture requires real process concurrency.');
}
$rows = [];
foreach ([...HandlerLines::HERE, ...HandlerLines::THERE] as $case) {
    Http::swap(new Factory);
    $ran = getenv('PAYLOAD_TOOLS_RAN');
    file_put_contents($ran, '');
    try {
        $answers = PayloadTools::ask($argv[2], HandlerLines::tools($argv[2], $case));
    } catch (Throwable $failure) {
        $answers = $failure::class.': '.$failure->getMessage();
    }
    $rows[$case] = ['answers' => $answers, 'ran' => file($ran, FILE_IGNORE_NEW_LINES)];
}
echo json_encode(['pid' => getmypid(), 'rows' => $rows], JSON_THROW_ON_ERROR).PHP_EOL;
