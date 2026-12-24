<?php

declare(strict_types=1);

/**
 * One-shot ALL-INKL hosting probe (SCOPE_RESET Block 0, simplified).
 * Upload, open in browser with ?t=TOKEN, copy output, delete this file.
 */

// Set before upload: php -r "echo bin2hex(random_bytes(32));"
const HOSTING_CHECK_TOKEN = 'REPLACE_WITH_64_HEX_CHARS_BEFORE_UPLOAD';

/** Optional absolute path outside webroot for probes; empty = sibling hosting_check_data/ */
const HOSTING_CHECK_DATA_DIR = '';

const BROUTER_TEST_URL = 'https://brouter.de/brouter?lonlats=2.650224,39.569678|2.698175,39.599549&profile=fastbike&alternativeidx=0&format=geojson&timode=0';

function hc_line(string $label, string $status, string $detail = ''): string
{
    $detail = $detail === '' ? '' : ' — ' . $detail;

    return sprintf('%-28s %s%s', $label, $status, $detail);
}

function hc_fail_http(int $code): never
{
    http_response_code($code === 404 ? 404 : 500);
    exit;
}

function hc_token(): string
{
    return $_GET['t'] ?? '';
}

function hc_token_ok(string $given): bool
{
    if (HOSTING_CHECK_TOKEN === 'REPLACE_WITH_64_HEX_CHARS_BEFORE_UPLOAD' || strlen(HOSTING_CHECK_TOKEN) < 32) {
        return false;
    }

    return $given !== '' && hash_equals(HOSTING_CHECK_TOKEN, $given);
}

function hc_data_dir(): string
{
    if (HOSTING_CHECK_DATA_DIR !== '') {
        return rtrim(HOSTING_CHECK_DATA_DIR, '/\\');
    }
    $base = dirname(__FILE__);
    $sibling = dirname($base) . '/hosting_check_data';
    if (is_dir($sibling) || is_writable(dirname($sibling))) {
        return $sibling;
    }

    return $base . '/hosting_check_data';
}

function hc_cleanup(string $dir, array $paths): void
{
    foreach ($paths as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
    if (is_dir($dir) && count(glob($dir . '/*') ?: []) === 0) {
        @rmdir($dir);
    }
}

if (!hc_token_ok(hc_token())) {
    hc_fail_http(404);
}

header('Content-Type: text/plain; charset=utf-8');

$lines = [];
$lines[] = 'OSM Route Monitor — Hosting-Prüfung (ein Aufruf)';
$lines[] = 'Zeit (UTC): ' . gmdate('c');
$lines[] = '';

// --- PHP environment ---
$phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
$lines[] = hc_line('PHP-Version', $phpOk ? 'PASS' : 'FAIL', PHP_VERSION);

$requiredExts = ['pdo_sqlite', 'curl', 'openssl', 'json', 'mbstring', 'xmlreader', 'zip'];
foreach ($requiredExts as $ext) {
    $lines[] = hc_line('Erweiterung ' . $ext, extension_loaded($ext) ? 'PASS' : 'FAIL');
}

$memory = ini_get('memory_limit') ?: 'unknown';
$memoryBytes = is_numeric($memory) ? (int) $memory : 0;
$memOk = $memoryBytes === 0 || $memoryBytes >= 128 * 1024 * 1024
    || preg_match('/^(\d+)\s*M/i', (string) $memory, $m) === 1 && (int) $m[1] >= 128;
$lines[] = hc_line('memory_limit', $memOk ? 'PASS' : 'INFO', (string) $memory);

$maxExec = ini_get('max_execution_time');
$lines[] = hc_line('max_execution_time', 'INFO', $maxExec === false || $maxExec === '' ? 'unknown' : (string) $maxExec . ' s');

$lines[] = hc_line('SAPI', 'INFO', PHP_SAPI);
$lines[] = '';

// --- SQLite ---
$sqlitePath = '';
$sqliteOk = false;
$probeDir = hc_data_dir();
$createdDir = false;
$tmpFiles = [];
try {
    if (!is_dir($probeDir)) {
        $createdDir = mkdir($probeDir, 0700, true);
        if (!$createdDir) {
            throw new RuntimeException('mkdir failed');
        }
    }
    $sqlitePath = $probeDir . '/probe.sqlite';
    $tmpFiles[] = $sqlitePath;
    $pdo = new PDO('sqlite:' . $sqlitePath, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE IF NOT EXISTS probe (id INTEGER PRIMARY KEY, v TEXT NOT NULL)');
    $pdo->exec("INSERT INTO probe (v) VALUES ('write-" . bin2hex(random_bytes(4)) . "')");
    $read = $pdo->query('SELECT COUNT(*) FROM probe')->fetchColumn();
    $sqliteOk = (int) $read >= 1;
} catch (Throwable $e) {
    $lines[] = hc_line('SQLite schreiben/lesen', 'FAIL', $e->getMessage());
    $sqliteOk = false;
}
if ($sqliteOk) {
    $lines[] = hc_line('SQLite schreiben/lesen', 'PASS');
}
$lines[] = '';

// --- flock (two handles) ---
$lockPath = $probeDir . '/worker_probe.lock';
$tmpFiles[] = $lockPath;
$flockOk = false;
$h1 = fopen($lockPath, 'c+b');
$h2 = fopen($lockPath, 'c+b');
if ($h1 !== false && $h2 !== false) {
    $got1 = flock($h1, LOCK_EX | LOCK_NB);
    $blocked = !flock($h2, LOCK_EX | LOCK_NB);
    if ($got1 && $blocked) {
        flock($h1, LOCK_UN);
        $flockOk = flock($h2, LOCK_EX | LOCK_NB);
        if ($flockOk) {
            flock($h2, LOCK_UN);
        }
    }
    fclose($h1);
    fclose($h2);
}
$lines[] = hc_line('flock (zwei Handles)', $flockOk ? 'PASS' : 'FAIL');
$lines[] = hc_line('flock nach Prozessende', 'INFO', 'ungeprüft (kein zweiter Prozess)');
$lines[] = '';

// --- write outside webroot ---
$webroot = str_replace('\\', '/', realpath(dirname(__FILE__)) ?: dirname(__FILE__));
$dataDir = $probeDir;
$dataDirNorm = str_replace('\\', '/', realpath($dataDir) ?: $dataDir);
$outside = !str_starts_with($dataDirNorm, $webroot);
$canWrite = is_dir($dataDir) && is_writable($dataDir);
$lines[] = hc_line('Datenverzeichnis beschreibbar', $canWrite ? 'PASS' : 'FAIL', $dataDirNorm);
$lines[] = hc_line('Datenverzeichnis außerhalb Webroot', $outside ? 'PASS' : 'INFO', $outside ? 'ja' : 'liegt im Webroot — für Produktion Pfad in config anpassen');
$lines[] = '';

// --- BRouter HTTPS ---
$brouterOk = false;
$brouterDetail = '';
if (!extension_loaded('curl')) {
    $lines[] = hc_line('BRouter HTTPS', 'FAIL', 'curl fehlt');
} else {
    $ch = curl_init(BROUTER_TEST_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'OSM-Route-Monitor-HostingCheck/1.0',
        CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip'],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        $brouterDetail = $err;
    } elseif ($status !== 200) {
        $brouterDetail = 'HTTP ' . $status;
    } else {
        $json = json_decode($body, true);
        $brouterOk = is_array($json) && isset($json['features'][0]);
        if (!$brouterOk) {
            $brouterDetail = 'keine GeoJSON-Feature';
        }
    }
    $lines[] = hc_line('BRouter HTTPS', $brouterOk ? 'PASS' : 'FAIL', $brouterDetail);
}
$lines[] = hc_line('KAS-Cron / Aufrufdauer', 'INFO', 'ungeprüft');
$lines[] = '';

// --- mail ---
$mailFn = function_exists('mail');
$lines[] = hc_line('PHP mail()', $mailFn ? 'PASS' : 'FAIL', $mailFn ? 'Funktion vorhanden' : 'nicht verfügbar');
$lines[] = hc_line('Zustellung Testmail', 'INFO', 'ungeprüft — keine Mail wird gesendet');
$lines[] = '';

hc_cleanup($probeDir, $tmpFiles);
if ($createdDir) {
    @rmdir($probeDir);
}

$lines[] = 'Ende. Diese Datei und ggf. hosting_check_data/ wieder löschen.';

echo implode("\n", $lines) . "\n";