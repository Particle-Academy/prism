<?php

declare(strict_types=1);

/**
 * Compares two checkouts of Prism on made-up provider answers. See README.md.
 *
 *     php tests/Comparison/compare.php <base> <head> [options]
 */

use Illuminate\Support\Str;
use Tests\Comparison\Differences;
use Tests\Comparison\Scenario;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const USAGE = <<<'TEXT'
Usage: php tests/Comparison/compare.php <base> <head> [options]

  <base> <head>         Folders with a checkout of Prism. They don't need a vendor folder.
  --providers=a,b       Default: all
  --modes=a,b           text, structured, stream or cut. Default: all
  --cases=500           Cases per provider and mode. `cut` always runs all of its cases.
  --seed=1              The same seed gives the same cases.
  --parallel=2          PHP processes at the same time.
  --accepted=file.json  Differences that are intended.
  --case=groq/text/12   Run one case and print everything about it.

Exits with 0 when nothing differs, 1 when something does, and 2 when it couldn't run.
TEXT;

const CASES_PER_PROCESS = 2500;

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");

    exit(2);
}

/**
 * @return array{0: resource, 1: string}
 */
function startWorker(string $checkout, string $output, int $seed, string $provider, string $mode, int $first, int $count): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/worker.php', $checkout, $output, (string) $seed, $provider, $mode, (string) $first, (string) $count],
        [1 => ['file', "{$output}.log", 'w'], 2 => ['file', "{$output}.log", 'a']],
        $pipes,
        options: ['bypass_shell' => true]
    );

    return $process === false ? fail('Could not start PHP') : [$process, $output];
}

function short(mixed $value, int $length = 400): string
{
    $json = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return strlen($json) > $length ? substr($json, 0, $length).' ...' : $json;
}

// Options

$options = ['providers' => null, 'modes' => null, 'cases' => '500', 'seed' => '1', 'parallel' => '2', 'accepted' => null, 'case' => null];
$checkouts = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z]+)=(.+)$/', $argument, $match) && array_key_exists($match[1], $options)) {
        $options[$match[1]] = $match[2];
    } elseif (str_starts_with($argument, '-')) {
        fail(USAGE);
    } else {
        $checkouts[] = is_file("{$argument}/src/Prism.php")
            ? str_replace('\\', '/', (string) realpath($argument))
            : fail("There is no checkout of Prism in {$argument}");
    }
}

if (count($checkouts) !== 2) {
    fail(USAGE);
}

$seed = (int) $options['seed'];
$cases = max(1, (int) $options['cases']);
$parallel = max(1, (int) $options['parallel']);
$providers = $options['providers'] === null ? Scenario::PROVIDERS : explode(',', $options['providers']);
$modes = $options['modes'] === null ? Scenario::MODES : explode(',', $options['modes']);

if ($options['case'] !== null) {
    [$provider, $mode, $number] = explode('/', $options['case']) + ['', '', ''];
    $providers = [$provider];
    $modes = [$mode];
}

if (array_diff($providers, Scenario::PROVIDERS) !== [] || array_diff($modes, Scenario::MODES) !== []) {
    fail(USAGE);
}

$accepted = [];

if ($options['accepted'] !== null) {
    $accepted = is_file($options['accepted']) ? json_decode((string) file_get_contents($options['accepted']), true) : null;

    if (! is_array($accepted)) {
        fail("Could not read {$options['accepted']}");
    }
}

// A folder of our own for the results, which is removed at the end.

$folder = sys_get_temp_dir().'/prism-comparison-'.bin2hex(random_bytes(6));
mkdir($folder);

register_shutdown_function(function () use ($folder): void {
    array_map(unlink(...), glob("{$folder}/*") ?: []);
    rmdir($folder);
});

// What to run

$jobs = [];

if ($options['case'] !== null) {
    $jobs[] = [$providers[0], $modes[0], (int) $number, 1];
} else {
    foreach ($providers as $provider) {
        foreach ($modes as $mode) {
            $total = $mode === 'cut' ? iterator_count(Scenario::cuts($provider)) : $cases;

            for ($first = 0; $first < $total; $first += CASES_PER_PROCESS) {
                $jobs[] = [$provider, $mode, $first, min(CASES_PER_PROCESS, $total - $first)];
            }
        }
    }
}

// One worker for each side of each job.
$waiting = [];

foreach ($jobs as $job => $arguments) {
    foreach ($checkouts as $side => $checkout) {
        $waiting[] = [$job, $side, $checkout, $arguments];
    }
}

// The comparison

$counts = [];
$kinds = [];
$acceptedCounts = [];
$coverage = ['two or more requests' => 0, 'a tool that ran' => 0, 'an exception' => 0];
$usedRules = [];

$acceptedBy = function (string $difference, array $settings, string $provider, string $mode) use ($accepted, &$usedRules): ?array {
    foreach ($accepted as $index => $rule) {
        if (Str::is($rule['difference'], $difference)
            && in_array($provider, $rule['providers'] ?? [$provider], true)
            && in_array($mode, $rule['modes'] ?? [$mode], true)
            && array_intersect_assoc($rule['when'] ?? [], $settings) === ($rule['when'] ?? [])) {
            $usedRules[$index] = true;

            return $rule + ['reason' => 'no reason given', 'whole_case' => false];
        }
    }

    return null;
};

$compare = function (int $job) use (&$counts, &$kinds, &$acceptedCounts, &$coverage, $jobs, $folder, $acceptedBy, $options): void {
    [$provider, $mode, , $expected] = $jobs[$job];
    $base = fopen("{$folder}/{$job}-0", 'r');
    $head = fopen("{$folder}/{$job}-1", 'r');
    $compared = 0;
    $name = "{$provider} {$mode}";
    $counts[$name] ??= ['cases' => 0, 'differ' => 0];

    while (($baseLine = fgets($base)) !== false && ($headLine = fgets($head)) !== false) {
        $compared++;
        $headRecord = json_decode($headLine, true);

        if ($options['case'] !== null) {
            foreach (['base' => $baseLine, 'head' => $headLine] as $side => $line) {
                echo "{$side}: ", json_encode(json_decode($line), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n\n";
            }
        }

        $coverage['two or more requests'] += count($headRecord['requests']) > 1 ? 1 : 0;
        $coverage['a tool that ran'] += $headRecord['tools'] === [] ? 0 : 1;
        $coverage['an exception'] += $headRecord['exception'] === null ? 0 : 1;

        if ($baseLine === $headLine) {
            continue;
        }

        $counts[$name]['differ']++;

        $new = [];

        foreach (Differences::between(json_decode($baseLine, true), $headRecord) as $difference => $values) {
            $rule = $acceptedBy($difference, $headRecord['settings'], $provider, $mode);

            if ($rule === null) {
                $new[$difference] = $values;

                continue;
            }

            $acceptedCounts[$rule['reason']][$name][$headRecord['case']] = true;

            if ($rule['whole_case'] && $new === []) {
                break;
            }
        }

        if ($new === []) {
            continue;
        }

        // A case counts once, as the kind of its first difference.
        $difference = array_key_first($new);
        $kinds[$difference] ??= ['where' => [], 'others' => [], 'size' => PHP_INT_MAX];
        $kinds[$difference]['where'][$name] = ($kinds[$difference]['where'][$name] ?? 0) + 1;

        foreach (array_slice(array_keys($new), 1) as $other) {
            $kinds[$difference]['others'][$other] = ($kinds[$difference]['others'][$other] ?? 0) + 1;
        }

        if ($headRecord['size'] < $kinds[$difference]['size']) {
            $kinds[$difference] = ['size' => $headRecord['size'], 'example' => $new[$difference], 'case' => $headRecord['case'], 'settings' => $headRecord['settings']] + $kinds[$difference];
        }
    }

    fclose($base);
    fclose($head);

    if ($compared !== $expected) {
        fail("{$name}: expected {$expected} cases, got {$compared}. ".short((string) file_get_contents("{$folder}/{$job}-0.log"), 2000));
    }

    $counts[$name]['cases'] += $compared;
    array_map(unlink(...), glob("{$folder}/{$job}-*") ?: []);
};

$run = function (array $waiting, int $parallel, Closure $finished) use ($folder, $seed): void {
    $running = [];

    while ($waiting !== [] || $running !== []) {
        while ($waiting !== [] && count($running) < $parallel) {
            [$job, $side, $checkout, $arguments] = array_shift($waiting);
            $running[] = [...startWorker($checkout, "{$folder}/{$job}-{$side}", $seed, ...$arguments), $job];
        }

        usleep(20_000);

        foreach ($running as $index => [$process, $output, $job]) {
            $status = proc_get_status($process);

            if ($status['running']) {
                continue;
            }

            proc_close($process);
            unset($running[$index]);

            if ($status['exitcode'] !== 0) {
                fail("A process failed: {$output}\n".short((string) file_get_contents("{$output}.log"), 3000));
            }

            $finished($job);
        }
    }
};

$started = microtime(true);

// The first start writes Testbench's cache, and two at the same time can get in each other's way.
$run([['start', 0, $checkouts[0], [$providers[0], 'text', 0, 1]]], 1, fn (): null => null);

$done = [];

$run($waiting, $parallel, function (int $job) use (&$done, $compare): void {
    $done[$job] = ($done[$job] ?? 0) + 1;

    if ($done[$job] === 2) {
        $compare($job);
    }
});

// The report

ksort($counts);

echo "base: {$checkouts[0]}\nhead: {$checkouts[1]}\nseed: {$seed}\n\n";

foreach ($counts as $name => $count) {
    printf("%-24s %6d cases %6d differ\n", $name, $count['cases'], $count['differ']);
}

printf("\n%d cases in %d seconds. With %s.\n", array_sum(array_column($counts, 'cases')), microtime(true) - $started, implode(', ', array_map(
    fn (string $what, int $count): string => "{$what}: {$count}",
    array_keys($coverage),
    $coverage
)));

$list = function (array $counts, int $limit = PHP_INT_MAX): string {
    arsort($counts);

    return implode(', ', array_map(
        fn (string $what, int $count): string => "{$what} ({$count})",
        array_keys(array_slice($counts, 0, $limit)),
        array_slice($counts, 0, $limit)
    )).(count($counts) > $limit ? ' and '.(count($counts) - $limit).' more' : '');
};

foreach ($acceptedCounts as $reason => $where) {
    echo "\nAccepted: {$reason}\n  ", $list(array_map(count(...), $where)), "\n";
}

uasort($kinds, fn (array $a, array $b): int => array_sum($b['where']) <=> array_sum($a['where']));

foreach ($kinds as $difference => $kind) {
    echo "\n* {$difference}\n  ", array_sum($kind['where']), ' cases: ', $list($kind['where']), "\n";

    if ($kind['others'] !== []) {
        echo '  with: ', $list($kind['others'], 8), "\n";
    }

    echo "  smallest: --case={$kind['case']} ", short(array_filter($kind['settings'], fn (mixed $value): bool => $value !== null && $value !== false)), "\n";
    echo '    base: ', short($kind['example']['base']), "\n";
    echo '    head: ', short($kind['example']['head']), "\n";
}

foreach (array_diff_key($accepted, $usedRules) as $rule) {
    echo "\nAccepted, but not seen in this run: {$rule['difference']}\n";
}

if ($kinds === []) {
    echo "\nNo ", $acceptedCounts === [] ? '' : 'other ', "differences.\n";

    exit(0);
}

exit(1);
