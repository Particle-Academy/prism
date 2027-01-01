<?php

declare(strict_types=1);

/**
 * Runs cases on one checkout and writes a line of JSON for each. Started by
 * compare.php:
 *
 *     php worker.php <checkout> <output> <seed> <provider> <mode> <first> <count>
 */

use Composer\Autoload\ClassLoader;
use Orchestra\Testbench\Foundation\Application;
use Prism\Prism\PrismServiceProvider;
use Tests\Comparison\Runner;
use Tests\Comparison\Scenario;

error_reporting(E_ALL & ~E_DEPRECATED);

[, $checkout, $output, $seed, $provider, $mode, $first, $count] = $argv;

// What doesn't use Laravel's HTTP client goes to a closed port on this machine.
foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'] as $name) {
    putenv("{$name}=http://127.0.0.1:9");
    $_SERVER[$name] = $_ENV[$name] = 'http://127.0.0.1:9';
}

/** @var ClassLoader $loader */
$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

// Prism itself comes from the checkout, everything else from this folder's vendor.
$loader->setPsr4('Prism\\Prism\\', ["{$checkout}/src"]);

spl_autoload_register(function (string $class) use ($checkout): void {
    $file = $checkout.'/src/'.str_replace('\\', '/', substr($class, strlen('Prism\\Prism\\'))).'.php';

    if (str_starts_with($class, 'Prism\\Prism\\') && is_file($file)) {
        require_once $file;
    }
}, prepend: true);

$app = Application::create(options: ['load_environment_variables' => false]);
$app->register(PrismServiceProvider::class);

$file = fopen($output, 'w') ?: throw new RuntimeException("Could not write to {$output}");
$runner = new Runner($checkout);

$write = function (array $scenario) use ($file, $runner): void {
    fwrite($file, json_encode($runner->run($scenario), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
};

$first = (int) $first;
$last = $first + (int) $count - 1;

if ($mode === 'cut') {
    foreach (Scenario::cuts($provider) as $number => $scenario) {
        if ($number >= $first && $number <= $last) {
            $write($scenario);
        }
    }
} else {
    for ($number = $first; $number <= $last; $number++) {
        $write(Scenario::random((int) $seed, $provider, $mode, $number));
    }
}

fclose($file);

// A class from anywhere else would make both sides the same without anybody noticing.
$expected = realpath("{$checkout}/src");

foreach (get_declared_classes() as $class) {
    if (str_starts_with($class, 'Prism\\Prism\\') && ! str_starts_with((string) (new ReflectionClass($class))->getFileName(), $expected.DIRECTORY_SEPARATOR)) {
        throw new RuntimeException("{$class} was not loaded from {$checkout}");
    }
}
