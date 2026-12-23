<?php

declare(strict_types=1);

namespace App\Ops;

/**
 * Offline environment checks for hosting sign-off (FEASIBILITY section 8, AUDIT-013).
 * Real HTTPS probes belong in tools/smoke_test.php (CLI only).
 */
final class HostingSmoke
{
    /**
     * @return list<array{ok: bool, label: string, detail: string}>
     */
    public static function runLocal(string $root): array
    {
        $results = [];
        $add = static function (bool $ok, string $label, string $detail = '') use (&$results): void {
            $results[] = ['ok' => $ok, 'label' => $label, 'detail' => $detail];
        };

        $add(version_compare(PHP_VERSION, '8.1.0', '>='), 'PHP version >= 8.1', PHP_VERSION);
        foreach (['pdo_sqlite', 'curl', 'openssl', 'json', 'mbstring'] as $ext) {
            $loaded = extension_loaded($ext);
            $add($loaded, "PHP extension: $ext", $loaded ? '' : 'not loaded');
        }
        $xmlOk = extension_loaded('xmlreader') || extension_loaded('libxml');
        $add($xmlOk, 'PHP extension: xmlreader or libxml');

        $dataDir = $root . '/data';
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0770, true);
        }
        $add(is_dir($dataDir) && is_writable($dataDir), 'data/ writable', $dataDir);

        $lockFile = $dataDir . '/smoke_flock_test';
        $fp = fopen($lockFile, 'c+b');
        $flockOk = $fp !== false && flock($fp, LOCK_EX | LOCK_NB);
        if ($fp !== false) {
            flock($fp, LOCK_UN);
            fclose($fp);
            unlink($lockFile);
        }
        $add($flockOk, 'flock() on data directory');

        $migrations = $root . '/migrations';
        $add(is_dir($migrations) && is_readable($migrations), 'migrations/ readable');

        $publicDir = $root . '/public';
        $add(is_dir($publicDir), 'public/ webroot');

        return $results;
    }

    /**
     * @param list<array{ok: bool, label: string, detail: string}> $results
     */
    public static function formatText(array $results): string
    {
        $lines = ['OSM Route Monitor — Hosting smoke', 'PHP ' . PHP_VERSION . ' (' . PHP_OS . ')', str_repeat('-', 60)];
        $failed = 0;
        foreach ($results as $row) {
            $mark = $row['ok'] ? 'OK' : 'FAIL';
            $line = "[$mark] {$row['label']}";
            if ($row['detail'] !== '') {
                $line .= ' — ' . $row['detail'];
            }
            $lines[] = $line;
            if (!$row['ok']) {
                $failed++;
            }
        }
        $lines[] = str_repeat('-', 60);
        $lines[] = $failed === 0 ? 'Summary: all checks passed.' : "Summary: $failed check(s) failed.";
        $lines[] = 'External sign-off (G1): record result in docs/SMOKE_TEST_RESULT.md after ALL-INKL run.';

        return implode("\n", $lines) . "\n";
    }
}