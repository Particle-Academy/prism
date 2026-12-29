<?php

// Removes one check at a time and lists the tests that turn red.
$P = 'src/Support/PublicUrl.php';
$M = 'src/ValueObjects/Media/Media.php';
$T = 'tests/ValueObjects/Media/PublicUrlContentTest.php';
$public = file_get_contents($P);

$mutations = [
    'scheme' => [$P, "['http', 'https'], true)) {", "['http', 'https'], true) && false) {"],
    'plain host characters' => [$P, "preg_match('/\A[a-z0-9._:-]+\z/i', \$host) !== 1 || ", ''],
    'backslash in the host' => [$P, ' || str_contains(static::authority($url), chr(92))', ''],
    'host did not resolve' => [$P, 'if ($addresses === []) {', 'if (false) {'],
    'all private ranges' => [$P, 'foreach (static::NOT_PUBLIC as $range) {', 'foreach ([] as $range) {'],
    'IPv6 outside 2000::/3' => [$P, "strlen(\$packed) === 16 && ! static::inRange(\$packed, '2000::/3')", 'false'],
    'IPv4 inside IPv6: NAT64' => [$P, "'64:ff9b::/96' => 12, ", ''],
    'IPv4 inside IPv6: 6to4' => [$P, ", '2002::/16' => 2", ''],
    'IPv4 inside IPv6: ISATAP' => [$P, '(ord($packed[8]) & 0xFC) === 0 &&', 'false &&'],
    'notation: all' => [$P, '$literal = static::literalAddress($host);', '$literal = null;'],
    'notation: hexadecimal' => [$P, '(int) hexdec(substr($part, 2))', 'null'],
    'notation: octal' => [$P, '(int) octdec($part)', '(int) $part'],
    'notation: fewer parts' => [$P, '$bytes = $index === count($parts) - 1 ? 4 - $index : 1;', '$bytes = 1;'],
    'notation: trailing dot' => [$P, "explode('.', rtrim(strtolower(\$host), '.'))", "explode('.', strtolower(\$host))"],
    'notation: invalid address' => [$P, "                return \$host;\n            }\n\n            \$value", "                return '8.8.8.8';\n            }\n\n            \$value"],
    'only the first address' => [$P, 'foreach ($addresses as $address) {', 'foreach (array_slice($addresses, 0, 1) as $address) {'],
    'check of redirects' => [$M, '$addresses = PublicUrl::assert($url, resolve(HostResolver::class));', '$addresses = $redirects === 0 ? PublicUrl::assert($url, resolve(HostResolver::class)) : [];'],
    'code of a refused redirect' => [$M, 'throw $redirects === 0', 'throw true'],
    'redirect that is not a url' => [$M, '} catch (InvalidArgumentException) {', '} catch (\DivisionByZeroError) {'],
    'number of redirects' => [$M, 'if ($redirects >= $maxRedirects) {', 'if ($redirects >= $maxRedirects + 100) {'],
    'size: refusal' => [$M, 'if ($body->getSize() > $maxBytes) {', 'if (false) {'],
    'size: stop of the download' => [$M, 'new DroppingStream($body, $maxBytes + 1)', 'new DroppingStream($body, PHP_INT_MAX)'],
    'time: of one request' => [$M, "'timeout' => \$seconds,", "'timeout' => 300,"],
    'time: of all requests' => [$M, '$deadline - microtime(true));', '(float) config(\'prism.request_timeout\', 30));'],
    'time: is up' => [$M, 'if ($seconds <= 0) {', 'if (false) {'],
    'pin: not sent' => [$M, "'curl' => [CURLOPT_RESOLVE => PublicUrl::curlResolve(\$url, \$addresses)],", ''],
    'pin: only the first address' => [$P, "            \$addresses\n        ));", "            array_slice(\$addresses, 0, 1)\n        ));"],
    'pin: port of the url' => [$P, "\$parts['port'] ?? (strtolower(", '(strtolower('],
    'pin: port of the scheme' => [$P, '? 443 : 80)', '? 80 : 80)'],
    'pin: IPv6 brackets' => [$P, '"[{$address}]"', '$address'],
    'pin: name with a trailing dot' => [$P, ", rtrim(\$host, '.').'.']", ']'],
    'pin: literal address' => [$P, 'FILTER_VALIDATE_IP) !== false', 'FILTER_VALIDATE_IP) === null'],
    'pin: ip version of the application' => [$M, 'if ($version !== null && ', 'if (false && '],
    'client redirects' => [$M, 'Http::withoutRedirecting()', 'Http::withOptions([])'],
    'error status' => [$M, 'if (! $response->successful()) {', 'if (false) {'],
    'no content' => [$M, "if (\$response->body() === '') {", 'if (false) {'],
];

preg_match('/NOT_PUBLIC = \[(.*?)\];/s', $public, $m);
preg_match_all("/'([^']+)'/", $m[1], $ranges);
foreach ($ranges[1] as $range) {
    $mutations["range {$range}"] = [$P, "'{$range}',", ''];
}

function red(string $test): array
{
    @unlink('junit.xml');
    exec("timeout 150 vendor/bin/pest {$test} --log-junit junit.xml > out.txt 2>&1", $o, $exit);
    $xml = @simplexml_load_file('junit.xml');
    if ($xml === false) {
        return ["NO RESULT, exit {$exit}: ".substr(trim((string) file_get_contents('out.txt')), -300)];
    }
    $names = [];
    foreach ($xml->xpath('//testcase[failure or error]') as $case) {
        $names[] = (string) $case['name'];
    }

    return $names;
}

$green = red($T);
echo 'BASELINE red: '.count($green).PHP_EOL.implode(PHP_EOL, $green).PHP_EOL;
$missing = $green;

foreach ($mutations as $name => [$file, $search, $replace]) {
    $source = file_get_contents($file);
    if (substr_count($source, $search) !== 1) {
        echo "MUTATION {$name}: search text found ".substr_count($source, $search)." times\n";
        $missing[] = $name;

        continue;
    }
    file_put_contents($file, str_replace($search, $replace, $source));
    exec('php -l '.$file, $o, $lint);
    $red = $lint === 0 ? red($T) : ['SYNTAX ERROR'];
    file_put_contents($file, $source);
    echo "MUTATION {$name}: ".count($red)." red\n";
    foreach ($red as $test) {
        echo "    {$test}\n";
    }
    if ($red === [] || $lint !== 0 || str_starts_with($red[0], 'NO RESULT')) {
        $missing[] = $name;
    }
}

echo 'NOT PROVEN: '.($missing === [] ? 'none' : implode(', ', $missing)).PHP_EOL;
exit($missing === [] ? 0 : 1);
