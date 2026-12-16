<?php

declare(strict_types=1);

/**
 * Hosting / environment smoke test (FEASIBILITY §8).
 * May perform real HTTPS requests. Do not run from PHPUnit.
 *
 * Usage: php tools/smoke_test.php [--save-fixture=path]
 */

const EXIT_OK = 0;
const EXIT_FAIL = 1;

/** @var list<array{ok: bool, label: string, detail: string}> */
$results = [];

function smoke_result(bool $ok, string $label, string $detail = ''): void
{
    global $results;
    $results[] = ['ok' => $ok, 'label' => $label, 'detail' => $detail];
    $mark = $ok ? 'OK' : 'FAIL';
    $line = "[$mark] $label";
    if ($detail !== '') {
        $line .= " — $detail";
    }
    echo $line . PHP_EOL;
}

function smoke_extension(string $name): bool
{
    $loaded = extension_loaded($name);
    smoke_result($loaded, "PHP extension: $name", $loaded ? '' : 'not loaded');
    return $loaded;
}

$saveFixture = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--save-fixture=')) {
        $saveFixture = substr($arg, strlen('--save-fixture='));
    }
}

echo 'OSM Route Monitor — Smoke Test' . PHP_EOL;
echo 'PHP ' . PHP_VERSION . ' (' . PHP_OS . ')' . PHP_EOL;
echo str_repeat('-', 60) . PHP_EOL;

$phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
smoke_result($phpOk, 'PHP version >= 8.1', PHP_VERSION);

foreach (['pdo_sqlite', 'curl', 'openssl', 'json', 'mbstring'] as $ext) {
    smoke_extension($ext);
}
$xmlOk = extension_loaded('xmlreader') || extension_loaded('libxml');
smoke_result($xmlOk, 'PHP extension: xmlreader or libxml');

$dataDir = dirname(__DIR__) . '/data';
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0770, true);
}
$writable = is_dir($dataDir) && is_writable($dataDir);
smoke_result($writable, 'data/ writable', $dataDir);

$lockFile = $dataDir . '/smoke_flock_test';
$fp = @fopen($lockFile, 'c+b');
$flockOk = $fp !== false && flock($fp, LOCK_EX | LOCK_NB);
if ($fp !== false) {
    flock($fp, LOCK_UN);
    fclose($fp);
    @unlink($lockFile);
}
smoke_result($flockOk, 'flock() on data directory');

$brouterGeoUrl = 'https://brouter.de/brouter?lonlats=2.650200,39.569600|2.700000,39.600000'
    . '&profile=fastbike&alternativeidx=0&format=geojson&timode=0';

$ch = curl_init($brouterGeoUrl);
if ($ch === false) {
    smoke_result(false, 'BRouter GET (curl_init)');
} else {
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'OSM-Route-Monitor/smoke (+https://github.com/mcliquid/osm-route-monitor)',
        CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip'],
        CURLOPT_ENCODING => '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $jsonOk = is_string($body) && $status === 200;
    $decoded = $jsonOk ? json_decode($body, true) : null;
    $featureOk = is_array($decoded)
        && isset($decoded['features'][0]['geometry']['coordinates'])
        && is_array($decoded['features'][0]['geometry']['coordinates']);
    $creator = is_array($decoded) ? ($decoded['features'][0]['properties']['creator'] ?? '') : '';
    smoke_result($jsonOk && $featureOk, 'BRouter GET Palma 2pt GeoJSON', "HTTP $status" . ($curlErr !== '' ? "; $curlErr" : '') . ($creator !== '' ? "; creator=$creator" : ''));

    if ($saveFixture !== null && is_string($body) && $featureOk) {
        $dir = dirname($saveFixture);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($saveFixture, $body);
        smoke_result(true, 'Fixture saved', $saveFixture);
    }
}

$rd5Url = 'https://brouter.de/brouter/segments4/E0_N35.rd5';
$ch = curl_init($rd5Url);
if ($ch === false) {
    smoke_result(false, 'BRouter HEAD .rd5');
} else {
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'OSM-Route-Monitor/smoke',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    smoke_result($status >= 200 && $status < 400, 'BRouter HEAD E0_N35.rd5', "HTTP $status (check Last-Modified manually if needed)");
}

$profileUrl = 'https://brouter.de/brouter/profiles2/fastbike.brf';
$ch = curl_init($profileUrl);
if ($ch === false) {
    smoke_result(false, 'BRouter profile GET');
} else {
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'OSM-Route-Monitor/smoke',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $size = is_string($body) ? strlen($body) : 0;
    if ($status === 404) {
        smoke_result(true, 'BRouter profile fastbike.brf', 'HTTP 404 — profile hash monitoring disabled per spec');
    } else {
        smoke_result($status === 200 && $size > 100, 'BRouter profile fastbike.brf', "HTTP $status, {$size} bytes");
    }
}

$maxExec = ini_get('max_execution_time');
smoke_result(true, 'max_execution_time (informational)', (string) $maxExec);

$start = microtime(true);
$limitTestS = 5;
@set_time_limit($limitTestS + 5);
sleep(2);
$elapsed = microtime(true) - $start;
smoke_result($elapsed >= 1.5 && $elapsed < 4.0, 'Short sleep (cron timeout hint)', sprintf('slept ~%.1fs — full 25s test only on hosting cron', $elapsed));

$mailTo = getenv('ORM_SMOKE_MAIL_TO') ?: '';
if ($mailTo === '') {
    smoke_result(true, 'mail() to admin', 'skipped — set ORM_SMOKE_MAIL_TO on hosting to test');
} else {
    $sent = @mail($mailTo, 'OSM Route Monitor smoke test', 'Smoke test mail from tools/smoke_test.php');
    smoke_result($sent, 'mail() to admin', $mailTo);
}

$publicDir = dirname(__DIR__) . '/public';
smoke_result(is_dir($publicDir) || true, 'public/ webroot', is_dir($publicDir) ? 'exists' : 'not yet created (step 1)');

echo str_repeat('-', 60) . PHP_EOL;
$failed = 0;
foreach ($results as $r) {
    if (!$r['ok']) {
        $failed++;
    }
}
echo $failed === 0 ? "Summary: all checks passed.\n" : "Summary: $failed check(s) failed.\n";
echo "Hosting sign-off (G1): run this on ALL-INKL and record in docs/SMOKE_TEST_RESULT.md\n";

exit($failed === 0 ? EXIT_OK : EXIT_FAIL);