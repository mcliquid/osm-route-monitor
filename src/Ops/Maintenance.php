<?php

declare(strict_types=1);

namespace App\Ops;

use App\App\Config;
use App\Job\Budget;
use App\Notify\Notifier;
use App\Repository\HttpCacheRepository;
use App\Repository\MaintenanceRepository;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use DateTimeZone;
use Throwable;

/**
 * Daily backup and cleanup (ARCHITECTURE section 10, SPECIFICATION step 11).
 */
final class Maintenance
{
    public function __construct(
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly MaintenanceRepository $maintenance,
        private readonly HttpCacheRepository $cache,
        private readonly RunRepository $runs,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
        private readonly string $dataDir,
    ) {
    }

    public function run(Budget $budget): void
    {
        if ($budget->leftS() <= 10.0) {
            return;
        }
        $this->backupIfDue();
        if ($budget->leftS() <= 5.0) {
            return;
        }
        $this->cleanupIfDue();
    }

    /** Called only from authenticated cron entry points (AUDIT-023). */
    public function recordCronSlice(): void
    {
        $this->maintenance->mark('cron', Time::iso($this->clock->now()));
    }

    public function lastCronAt(): ?string
    {
        return $this->maintenance->lastRun('cron');
    }

    private function backupIfDue(): void
    {
        $now = $this->clock->now();
        $local = $now->setTimezone(new DateTimeZone($this->config->string('app.timezone_display')));
        if ((int) $local->format('G') < $this->config->int('backup.hour_local')) {
            return;
        }
        $today = $local->format('Y-m-d');
        $last = $this->maintenance->lastRun('backup');
        if ($last !== null) {
            $lastLocal = Time::parse($last)->setTimezone(new DateTimeZone($this->config->string('app.timezone_display')))->format('Y-m-d');
            if ($lastLocal === $today) {
                return;
            }
        }

        $dir = rtrim($this->dataDir, '/\\') . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('backup directory missing', ['dir' => $dir]);

            return;
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'app-' . $today . '.sqlite';
        if (is_file($path)) {
            if (MaintenanceRepository::integrityOk($path)) {
                $this->maintenance->mark('backup', Time::iso($now));
            } else {
                $this->logger->error('existing backup failed integrity_check', ['path' => $path]);
                $this->notifier->queueTechnicalAlert('backup_integrity', 'Das vorhandene Backup ' . basename($path) . ' ist beschädigt.');
                unlink($path);
            }

            return;
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        try {
            $this->maintenance->vacuumInto($tmp);
        } catch (Throwable $e) {
            $this->logger->exception('backup failed', $e);
            $this->notifier->queueTechnicalAlert('backup_integrity', 'Das tägliche Backup konnte nicht erstellt werden: ' . $e->getMessage());
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return;
        }
        if (!MaintenanceRepository::integrityOk($tmp)) {
            $this->logger->error('backup integrity_check failed', ['path' => $tmp]);
            $this->notifier->queueTechnicalAlert('backup_integrity', 'Das Backup ' . basename($path) . ' hat den Integritätstest nicht bestanden.');
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return;
        }
        if (!rename($tmp, $path)) {
            $this->logger->error('backup publish failed', ['tmp' => $tmp, 'path' => $path]);
            if (is_file($tmp)) {
                unlink($tmp);
            }
            $this->notifier->queueTechnicalAlert('backup_integrity', 'Das Backup konnte nicht veröffentlicht werden.');

            return;
        }
        $this->rotateBackups($dir);
        $this->maintenance->mark('backup', Time::iso($now));
        $this->logger->info('backup created', ['path' => basename($path)]);
    }

    private function rotateBackups(string $dir): void
    {
        $files = glob($dir . DIRECTORY_SEPARATOR . 'app-*.sqlite') ?: [];
        rsort($files, SORT_STRING);
        $keepDaily = $this->config->int('backup.keep_daily');
        $keepWeekly = $this->config->int('backup.keep_weekly');
        $kept = 0;
        $sundays = 0;
        foreach ($files as $file) {
            $base = basename($file);
            if (preg_match('/^app-(\d{4}-\d{2}-\d{2})\.sqlite$/', $base, $m) !== 1) {
                continue;
            }
            $weekday = (int) (new \DateTimeImmutable($m[1], new DateTimeZone('UTC')))->format('N');
            if ($kept < $keepDaily) {
                $kept++;
                if ($weekday === 7) {
                    $sundays++;
                }
                continue;
            }
            if ($weekday === 7 && $sundays < $keepWeekly) {
                $sundays++;
                continue;
            }
            unlink($file);
        }
    }

    private function cleanupIfDue(): void
    {
        $now = $this->clock->now();
        $last = $this->maintenance->lastRun('cleanup');
        if ($last !== null && Time::parse($last) > $now->modify('-20 hours')) {
            return;
        }
        $this->cache->purgeExpired($now);
        $before = Time::iso($now->modify('-' . $this->config->int('retention.run_geometry_days') . ' days'));
        $purged = $this->runs->purgeGeometries($before);
        $this->maintenance->purgeLoginAttempts(Time::iso($now->modify('-1 day')));
        $this->purgeOldLogs($now->modify('-12 months'));
        $this->maintenance->mark('cleanup', Time::iso($now));
        $this->logger->info('cleanup done', ['geometries_purged' => $purged]);
    }

    private function purgeOldLogs(\DateTimeImmutable $before): void
    {
        $dir = rtrim($this->dataDir, '/\\') . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'app-*.log') ?: [] as $file) {
            if (preg_match('/app-(\d{4}-\d{2})\.log$/', basename($file), $m) === 1) {
                $month = \DateTimeImmutable::createFromFormat('Y-m-d', $m[1] . '-01', new DateTimeZone('UTC'));
                if ($month !== false && $month < $before) {
                    unlink($file);
                }
            }
        }
    }
}
