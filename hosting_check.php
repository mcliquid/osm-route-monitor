<?php

declare(strict_types=1);

/**
 * Block 0: standalone hosting check (docs/SCOPE_RESET.md §9). Not part of the application.
 * Delete this file and hosting_check_data/ after recording results.
 *
 * Web:  hosting_check.php?t=<TOKEN>&action=<name>
 * CLI:  php hosting_check.php <TOKEN> <action> [extra args]
 */

// --- Set a fresh random token before upload (e.g. php -r "echo bin2hex(random_bytes(32));") ---
const HOSTING_CHECK_TOKEN = 'REPLACE_WITH_64_HEX_CHARS_BEFORE_UPLOAD';

/** Only if the script is not in webroot: absolute path, e.g. /kunden/.../hosting_check_data */
const HOSTING_CHECK_DATA_DIR = '';

const BROUTER_URL = 'https://brouter.de/brouter?lonlats=2.650200,39.569600|2.700000,39.600000&profile=fastbike&alternativeidx=0&format=geojson&timode=0';

function hc_data_dir(): string
{
    return HOSTING_CHECK_DATA_DIR !== ''
        ? HOSTING_CHECK_DATA_DIR
        : dirname(__DIR__) . '/hosting_check_data';
}

function hc_fail(int $code, string $msg): never
{
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code($code === 0 ? 200 : ($code >= 400 ? $code : 500));
    echo $msg . "\n";
    exit($code === 0 ? 0 : 1);
}

function hc_token_ok(string $given): bool
{
    if (HOSTING_CHECK_TOKEN === 'REPLACE_WITH_64_HEX_CHARS_BEFORE_UPLOAD' || strlen(HOSTING_CHECK_TOKEN) < 32) {
        return false;
    }
    return $given !== '' && hash_equals(HOSTING_CHECK_TOKEN, $given);
}

function hc_log(string $question, string $label, bool $ok, string $detail = ''): void
{
    $dir = hc_data_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $row = [
        'ts' => gmdate('c'),
        'sapi' => PHP_SAPI,
        'q' => $question,
        'label' => $label,
        'ok' => $ok,
        'detail' => $detail,
    ];
    file_put_contents($dir . '/results.jsonl', json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

function hc_out(string $text, int $exit = 0): never
{
    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $text;
    if (!str_ends_with($text, "\n")) {
        echo "\n";
    }
    exit($exit);
}

/** @return array{0: string, 1: string, 2: string} */
function hc_args(): array
{
    if (PHP_SAPI === 'cli') {
        global $argc, $argv;
        $token = $argv[1] ?? '';
        $action = $argv[2] ?? 'menu';
        $extra = $argv[3] ?? '';
        return [$token, $action, $extra];
    }
    return [$_GET['t'] ?? '', $_GET['action'] ?? 'menu', $_GET['extra'] ?? ''];
}

[$token, $action, $extra] = hc_args();
if (!hc_token_ok($token)) {
    hc_fail(404, 'Not found');
}

if (!is_dir(hc_data_dir())) {
    mkdir(hc_data_dir(), 0700, true);
}

switch ($action) {
    case 'menu':
        hc_out(
            "OSM Route Monitor — Block 0 Hosting-Prüfung\n"
            . 'PHP ' . PHP_VERSION . ' · ' . PHP_SAPI . ' · ' . PHP_OS . "\n\n"
            . "Aktionen (gleiches t=):\n"
            . "  q1_env          — PHP, Erweiterungen, memory_limit\n"
            . "  q3_sqlite       — SQLite schreiben (zweimal ausführen: 1 und 2)\n"
            . "  q3_webroot      — Hinweis + Zufallsdatei zum manuellen Abruf\n"
            . "  q2_flock_hold   — Sperre halten ~90s (Tab 2: q2_flock_probe)\n"
            . "  q2_flock_probe  — während hold: zweiter Aufruf blockiert?\n"
            . "  q2_flock_abort  — Sperre halten, Prozessende (ohne fclose)\n"
            . "  q2_flock_acquire — nach abort: Sperre wieder frei?\n"
            . "  q4_sleep&extra=10|25|40 — Laufzeitstufe (auch per KAS-Cron)\n"
            . "  q4_ping         — Zeitstempel für Cron-Abstand\n"
            . "  q5_brouter      — HTTPS BRouter, Zertifikat prüfen\n"
            . "  q6_mail&extra=ihre@mail.de — Testmail\n"
            . "  log             — bisherige Ergebnisse\n"
            . "  destroy         — Dateien löschen (extra=CONFIRM)\n"
        );

    case 'q1_env':
        $ok = version_compare(PHP_VERSION, '8.2.0', '>=');
        hc_log('Q1', 'PHP >= 8.2', $ok, PHP_VERSION);
        foreach (['pdo_sqlite', 'curl', 'openssl', 'json', 'mbstring'] as $ext) {
            $l = extension_loaded($ext);
            hc_log('Q1', "ext:$ext", $l, $l ? '' : 'missing');
        }
        $xml = extension_loaded('xmlreader') || extension_loaded('libxml');
        hc_log('Q1', 'ext:xmlreader|libxml', $xml);
        $mem = ini_get('memory_limit') ?: '0';
        $memBytes = hc_parse_mem($mem);
        $memOk = $memBytes === 0 || $memBytes >= 128 * 1024 * 1024;
        hc_log('Q1', 'memory_limit >= 128M', $memOk, (string) $mem);
        hc_out("Q1 fertig. Siehe action=log\n", $ok && $xml && $memOk ? 0 : 1);

    case 'q3_sqlite':
        $pass = (int) ($extra !== '' ? $extra : ($_GET['pass'] ?? '1'));
        $db = hc_data_dir() . '/probe.sqlite';
        try {
            $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=DELETE;');
            $pdo->exec('CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
            $pdo->exec('INSERT INTO t(n) VALUES(' . $pass . ')');
            $cnt = (int) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn();
            $twoCalls = $pass >= 2 && $cnt >= 2;
            hc_log('Q3', 'sqlite write outside webroot', true, $db);
            hc_log('Q3', 'second call appended row', $twoCalls, "rows=$cnt pass=$pass");
        } catch (Throwable $e) {
            hc_log('Q3', 'sqlite', false, $e->getMessage());
            hc_out('Q3 FAIL: ' . $e->getMessage() . "\n", 1);
        }
        hc_out("Q3 pass $pass OK (rows=$cnt). " . ($pass < 2 ? "Noch einmal mit pass=2.\n" : "Zwei Aufrufe erledigt.\n"));

    case 'q3_webroot':
        $probe = hc_data_dir() . '/secret_' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($probe, 'should-not-be-web-accessible');
        $rel = basename($probe);
        hc_log('Q3', 'data file created', true, $probe);
        hc_out(
            "Q3 Webroot: Daten liegen NICHT unter der Domain:\n"
            . '  ' . hc_data_dir() . "\n"
            . "Im Browser (ohne Login) testen, z. B.:\n"
            . "  https://<Ihre-Domain>/hosting_check_data/$rel\n"
            . "Erwartung: 403/404, niemals Dateiinhalt.\n"
            . "Manuell notieren und in docs/SMOKE_TEST_RESULT.md eintragen.\n"
        );

    case 'q2_flock_hold':
        ignore_user_abort(true);
        @set_time_limit(120);
        $fp = fopen(hc_data_dir() . '/worker.lock', 'c+b');
        if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
            hc_log('Q2', 'flock hold', false, 'could not acquire');
            hc_out("Q2 FAIL: Sperre nicht erhalten\n", 1);
        }
        hc_log('Q2', 'flock hold started', true, 'pid=' . getmypid());
        if (PHP_SAPI !== 'cli') {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "Q2: Sperre aktiv 90s. Jetzt q2_flock_probe in zweitem Tab.\n";
        if (function_exists('flush')) {
            flush();
        }
        sleep(90);
        flock($fp, LOCK_UN);
        fclose($fp);
        hc_log('Q2', 'flock hold ended', true);
        hc_out("Q2: Sperre freigegeben.\n");

    case 'q2_flock_probe':
        $fp = fopen(hc_data_dir() . '/worker.lock', 'c+b');
        $got = $fp !== false && flock($fp, LOCK_EX | LOCK_NB);
        if ($got) {
            flock($fp, LOCK_UN);
            fclose($fp);
            hc_log('Q2', 'concurrent call blocked', false, 'second call got lock — hold missing?');
            hc_out("Q2 FAIL: Zweiter Aufruf bekam die Sperre (hold läuft nicht?)\n", 1);
        }
        if ($fp !== false) {
            fclose($fp);
        }
        hc_log('Q2', 'concurrent call blocked', true);
        hc_out("Q2 OK: Zweiter Aufruf ohne Sperre (NB abgewiesen).\n");

    case 'q2_flock_abort':
        $fp = fopen(hc_data_dir() . '/worker.lock', 'c+b');
        if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
            hc_out("Q2 FAIL: Sperre nicht erhalten\n", 1);
        }
        hc_log('Q2', 'flock abort (process end releases)', true);
        // shortcut: lock handle leaked on purpose — released on process shutdown
        exit(0);

    case 'q2_flock_acquire':
        $fp = fopen(hc_data_dir() . '/worker.lock', 'c+b');
        $got = $fp !== false && flock($fp, LOCK_EX | LOCK_NB);
        if (!$got) {
            if ($fp !== false) {
                fclose($fp);
            }
            hc_log('Q2', 'lock free after abort', false, 'still held');
            hc_out("Q2 FAIL: Sperre noch belegt\n", 1);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        hc_log('Q2', 'lock free after abort', true);
        hc_out("Q2 OK: Sperre nach Prozessende wieder verfügbar.\n");

    case 'q4_sleep':
        $sec = max(1, min(45, (int) ($extra !== '' ? $extra : ($_GET['sec'] ?? '10'))));
        ignore_user_abort(true);
        @set_time_limit($sec + 15);
        $t0 = microtime(true);
        hc_log('Q4', "sleep start {$sec}s", true, 'max_execution_time=' . ini_get('max_execution_time'));
        sleep($sec);
        $elapsed = round(microtime(true) - $t0, 2);
        $ok = $elapsed >= $sec - 0.5;
        hc_log('Q4', "sleep done {$sec}s", $ok, "elapsed={$elapsed}s sapi=" . PHP_SAPI);
        hc_out("Q4: angefordert {$sec}s, gelaufen {$elapsed}s (" . PHP_SAPI . ")\n", $ok ? 0 : 1);

    case 'q4_ping':
        hc_log('Q4', 'cron ping', true, 'wall=' . date('c'));
        hc_out('Q4 ping ' . date('c') . "\n");

    case 'q5_brouter':
        $ch = curl_init(BROUTER_URL);
        if ($ch === false) {
            hc_log('Q5', 'brouter', false, 'curl_init');
            hc_out("Q5 FAIL\n", 1);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'OSM-Route-Monitor/hosting-check',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        $ssl = curl_getinfo($ch, CURLINFO_SSL_VERIFYRESULT);
        curl_close($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        $geo = is_array($json) && isset($json['features'][0]['geometry']['coordinates']);
        $ok = $status === 200 && $err === '' && $ssl === 0 && $geo;
        hc_log('Q5', 'HTTPS BRouter + cert', $ok, "http=$status ssl=$ssl" . ($err !== '' ? " err=$err" : ''));
        hc_out($ok ? "Q5 OK HTTP $status\n" : "Q5 FAIL HTTP $status $err\n", $ok ? 0 : 1);

    case 'q6_mail':
        $to = $extra !== '' ? $extra : ($_GET['to'] ?? '');
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            hc_out("Q6: extra=<gültige E-Mail> angeben\n", 1);
        }
        $subj = 'OSM Route Monitor — Hosting-Prüfung Block 0';
        $body = "Testmail von hosting_check.php\n" . date('c') . "\nHost: " . ($_SERVER['HTTP_HOST'] ?? 'cli');
        $sent = @mail($to, $subj, $body, 'Content-Type: text/plain; charset=utf-8');
        hc_log('Q6', 'mail()', (bool) $sent, $to);
        hc_out($sent ? "Q6: mail() akzeptiert für $to — Posteingang prüfen.\n" : "Q6 FAIL: mail() returned false\n", $sent ? 0 : 1);

    case 'log':
        $log = hc_data_dir() . '/results.jsonl';
        if (!is_file($log)) {
            hc_out("(noch keine Einträge)\n");
        }
        hc_out(file_get_contents($log) ?: '');

    case 'destroy':
        if ($extra !== 'CONFIRM' && ($_GET['confirm'] ?? '') !== 'CONFIRM') {
            hc_out("destroy nur mit extra=CONFIRM\n", 1);
        }
        $dir = hc_data_dir();
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                is_file($f) && unlink($f);
            }
            rmdir($dir);
        }
        $self = __FILE__;
        hc_out("Daten gelöscht. Diese Datei manuell entfernen: $self\n");
        break;

    default:
        hc_out("Unbekannte action: $action\n", 1);
}

function hc_parse_mem(string $limit): int
{
    if ($limit === '-1') {
        return 0;
    }
    $n = (int) $limit;
    $u = strtoupper(substr(trim($limit), -1));
    return match ($u) {
        'G' => $n * 1024 * 1024 * 1024,
        'M' => $n * 1024 * 1024,
        'K' => $n * 1024,
        default => $n,
    };
}