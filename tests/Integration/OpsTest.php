<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;
use App\Db\Migrator;
use App\Job\Budget;
use App\Repository\MaintenanceRepository;
use App\Support\Time;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use App\Tests\Support\TempDir;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class OpsTest extends TestCase
{
    /** T-OPS-01 */
    public function testDailyBackupCreatesFileAndRotates(): void
    {
        $sqliteDir = new TempDir();
        $h = new JobHarness(
            configExtra: ['backup' => ['hour_local' => 0, 'keep_daily' => 2, 'keep_weekly' => 1]],
            fake: RouteHarness::fakeForLine(3000.0),
            sqlitePath: $sqliteDir->path . DIRECTORY_SEPARATOR . 'app.sqlite',
        );
        RouteHarness::createDraft($h);

        $h->maintenance->run(new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        $backupDir = $h->tmp->path . DIRECTORY_SEPARATOR . 'backups';
        $today = $h->clock->now()->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $backup = $backupDir . DIRECTORY_SEPARATOR . 'app-' . $today . '.sqlite';
        self::assertFileExists($backup);
        self::assertTrue(MaintenanceRepository::integrityOk($backup));

        for ($i = 1; $i <= 5; $i++) {
            $day = $h->clock->now()->modify('-' . $i . ' days')->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
            copy($backup, $backupDir . DIRECTORY_SEPARATOR . 'app-' . $day . '.sqlite');
        }
        $h->maintenanceRepo->mark('backup', Time::iso($h->clock->now()->modify('-1 day')));
        $h->clock->advance('+1 day');
        $h->maintenance->run(new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        $files = glob($backupDir . DIRECTORY_SEPARATOR . 'app-*.sqlite') ?: [];
        self::assertLessThanOrEqual(4, count($files));
        unset($h);
        $sqliteDir->remove();
    }

    /** T-OPS-02 */
    public function testBackupRunsOnlyOncePerDay(): void
    {
        $sqliteDir = new TempDir();
        $h = new JobHarness(
            configExtra: ['backup' => ['hour_local' => 0]],
            fake: RouteHarness::fakeForLine(3000.0),
            sqlitePath: $sqliteDir->path . DIRECTORY_SEPARATOR . 'app.sqlite',
        );
        $budget = new Budget($h->clock, $h->clock->now()->modify('+60 seconds'));
        $h->maintenance->run($budget);
        $dir = $h->tmp->path . DIRECTORY_SEPARATOR . 'backups';
        $count1 = count(glob($dir . DIRECTORY_SEPARATOR . 'app-*.sqlite') ?: []);
        $h->maintenance->run($budget);
        $count2 = count(glob($dir . DIRECTORY_SEPARATOR . 'app-*.sqlite') ?: []);
        self::assertSame($count1, $count2);
        unset($h);
        $sqliteDir->remove();
    }

    /** T-OPS-03 */
    public function testExportZipContainsDbAndGpx(): void
    {
        $sqliteDir = new TempDir();
        $h = new JobHarness(
            fake: RouteHarness::fakeForLine(3000.0),
            sqlitePath: $sqliteDir->path . DIRECTORY_SEPARATOR . 'app.sqlite',
        );
        $routeId = RouteHarness::createDraft($h);

        $export = $h->exporter->export();
        self::assertFileExists($export['path']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($export['path']));
        self::assertNotFalse($zip->locateName('app.sqlite'));
        self::assertNotFalse($zip->locateName('exported_at.txt'));
        $foundGpx = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && str_starts_with($name, 'gpx/' . $routeId . '/')) {
                $foundGpx = true;
            }
        }
        self::assertTrue($foundGpx);
        $zip->close();
        unset($h);
        $sqliteDir->remove();
    }

    /** T-OPS-04 */
    public function testRetentionNullsOldGeometriesExceptOpenFindings(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0), configExtra: [
            'retention' => ['run_geometry_days' => 90],
            'backup' => ['hour_local' => 23],
        ]);
        $routeId = RouteHarness::activeRoute($h);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $oldIso = Time::iso($h->clock->now()->modify('-100 days'));

        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', $oldIso);
        $h->db->execute(
            "UPDATE check_runs SET status = 'completed', finished_at = ?, geometry = ?, length_m = 100 WHERE id = ?",
            [$oldIso, RouteHarness::encodedLine(100.0), $runId],
        );

        $keepRun = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', $oldIso);
        $h->db->execute(
            "UPDATE check_runs SET status = 'completed', finished_at = ?, geometry = ?, length_m = 100 WHERE id = ?",
            [$oldIso, RouteHarness::encodedLine(100.0), $keepRun],
        );
        $h->db->execute(
            "INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m, first_run_id, last_seen_run_id, latest_deviation_id, fingerprint, created_at, updated_at)
             VALUES (?, ?, 'detour', 'open', 'major', 'x', 0, 1, ?, ?, NULL, 'fp', ?, ?)",
            [$routeId, $ref->id, $keepRun, $keepRun, $oldIso, $oldIso],
        );

        $purged = $h->runs->purgeGeometries(Time::iso($h->clock->now()->modify('-90 days')));
        self::assertGreaterThanOrEqual(1, $purged);
        self::assertNull($h->db->fetchValue('SELECT geometry FROM check_runs WHERE id = ?', [$runId]));
        self::assertNotNull($h->db->fetchValue('SELECT geometry FROM check_runs WHERE id = ?', [$keepRun]));
    }

    /** T-OPS-05 */
    public function testRestoreFromBackupStartsCleanly(): void
    {
        $sqliteDir = new TempDir();
        $h = new JobHarness(
            configExtra: ['backup' => ['hour_local' => 0]],
            fake: RouteHarness::fakeForLine(3000.0),
            sqlitePath: $sqliteDir->path . DIRECTORY_SEPARATOR . 'app.sqlite',
        );
        $routeId = RouteHarness::createDraft($h, name: 'Restore-Probe');
        $h->maintenance->run(new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        $today = $h->clock->now()->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $backup = $h->tmp->path . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'app-' . $today . '.sqlite';
        self::assertFileExists($backup);

        $restoredDir = new TempDir();
        $restoredPath = $restoredDir->path . DIRECTORY_SEPARATOR . 'app.sqlite';
        copy($backup, $restoredPath);
        $db = Database::open($restoredPath);
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', $h->clock))->migrate();
        $row = $db->fetchOne('SELECT name FROM routes WHERE id = ?', [$routeId]);
        self::assertSame('Restore-Probe', $row['name'] ?? null);
        unset($db, $h);
        $sqliteDir->remove();
        $restoredDir->remove();
    }
}
