<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Concurrency\HandlerCases;
use Tests\Fixtures\Concurrency\PayloadTools;
use Tests\Fixtures\Concurrency\RandomHandlers;
use Tests\Fixtures\Concurrency\WrittenHandlers;

ini_set('display_errors', 'stderr');
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('concurrency.default', 'process');
if (! Concurrency::driver() instanceof ProcessDriver) {
    throw new RuntimeException('Fixture requires real process concurrency.');
}
if ($argv[2] === 'random') {
    $random = new RandomHandlers((int) $argv[3]);
    $handlers = $random->load($argv[1].'/handlers.php', 8);
    // The file was written after this process began, and did not change since it was loaded.
    $_SERVER['REQUEST_TIME'] = time() + 60;
    echo json_encode(['sync' => $random->run('sync', $handlers), 'process' => $random->run('process', $handlers)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if ($argv[2] === 'written') {
    $handlers = array_diff_key(WrittenHandlers::cases($argv[1].'/handlers.php'), array_flip(WrittenHandlers::NOT_BY_NAME));
    $_SERVER['REQUEST_TIME'] = time() + 60;
    $rows = array_map(fn (array $some): array => (new RandomHandlers(0))->run('process', $some), array_chunk($handlers, 6, true));
    echo json_encode(array_merge_recursive(...$rows), JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
$rows = [];
foreach ([...HandlerCases::here(), ...HandlerCases::THERE] as $case) {
    Http::swap(new Factory);
    $ran = getenv('PAYLOAD_TOOLS_RAN');
    file_put_contents($ran, '');
    try {
        $answers = PayloadTools::ask($argv[2], HandlerCases::tools($argv[2], $case));
    } catch (Throwable $failure) {
        $answers = $failure::class.': '.$failure->getMessage();
    }
    $rows[$case] = ['answers' => $answers, 'ran' => file($ran, FILE_IGNORE_NEW_LINES)];
}
echo json_encode(['pid' => getmypid(), 'rows' => $rows], JSON_THROW_ON_ERROR).PHP_EOL;
