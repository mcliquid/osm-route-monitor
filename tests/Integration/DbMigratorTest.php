<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;
use App\Db\Migrator;
use App\Support\FrozenClock;
use App\Tests\Support\TempDir;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DbMigratorTest extends TestCase
{
    private const EXPECTED_TABLES = [
        'schema_migrations', 'routes', 'waypoint_sets', 'reference_routes', 'check_runs', 'check_chunks',
        'deviations', 'findings', 'finding_events', 'attributions', 'candidate_objects', 'changesets',
        'http_cache', 'api_usage', 'provider_state', 'manual_checks', 'locks', 'notifications',
        'login_attempts', 'maintenance',
    ];

    private string $migrations;

    protected function setUp(): void
    {
        $this->migrations = dirname(__DIR__, 2) . '/migrations';
    }

    /**
     * T-DB-01: empty database -> all tables, every migration recorded in schema_migrations
     * (001 = initial schema, 002 = purge trigger fix, 003 = job columns); a second run is idempotent.
     */
    public function testMigratesEmptyDatabaseAndIsIdempotent(): void
    {
        $db = Database::memory();
        $migrator = new Migrator($db, $this->migrations, new FrozenClock('2027-01-15T12:00:00Z'));

        self::assertSame([1, 2, 3, 4], $migrator->migrate());

        $tables = array_column(
            $db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"),
            'name',
        );
        foreach (self::EXPECTED_TABLES as $table) {
            self::assertContains($table, $tables, "Table {$table} missing");
        }

        $rows = $db->fetchAll('SELECT version, applied_at FROM schema_migrations ORDER BY version');
        self::assertSame([1, 2, 3, 4], array_column($rows, 'version'));
        self::assertSame('2027-01-15T12:00:00Z', $rows[0]['applied_at']);

        self::assertSame([], $migrator->migrate());
        self::assertSame(4, $db->fetchValue('SELECT COUNT(*) FROM schema_migrations'));
    }

    public function testEveryMigrationFileIsRecordedAndTriggersExist(): void
    {
        $db = $this->migratedDb();

        $files = glob($this->migrations . '/*.sql');
        self::assertIsArray($files);
        self::assertSame(count($files), $db->fetchValue('SELECT COUNT(*) FROM schema_migrations'));

        $triggers = array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'trigger'"), 'name');
        sort($triggers);
        self::assertSame([
            'trg_reference_confirmed_at_no_clear',
            'trg_reference_confirmed_status',
            'trg_reference_immutable',
            'trg_reference_immutable_meta',
            'trg_reference_no_delete',
            'trg_route_no_purge',
        ], $triggers);
    }

    public function testDatabaseUsesRequiredPragmas(): void
    {
        $tmp = new TempDir();
        $db = null;
        try {
            $db = Database::open($tmp->path . '/data/app.sqlite');

            self::assertSame(1, $db->fetchValue('PRAGMA foreign_keys'));
            self::assertSame('delete', $db->fetchValue('PRAGMA journal_mode'));
            self::assertSame(5000, $db->fetchValue('PRAGMA busy_timeout'));
        } finally {
            $db = null; // release the file handle first (Windows cannot delete open files)
            $tmp->remove();
        }
    }

    /** T-DB-04: second active run for the same route violates the unique index. */
    public function testOnlyOneActiveRunPerRoute(): void
    {
        $db = $this->migratedDb();
        $routeId = DbFixtures::insertRoute($db);
        $setId = DbFixtures::insertWaypointSet($db, $routeId);

        DbFixtures::insertRun($db, $routeId, $setId, 'queued');
        DbFixtures::insertRun($db, $routeId, $setId, 'completed');
        DbFixtures::insertRun($db, $routeId, $setId, 'completed');

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed/');
        DbFixtures::insertRun($db, $routeId, $setId, 'routing');
    }

    public function testFailingMigrationIsRolledBackAndNotRecorded(): void
    {
        $tmp = new TempDir();
        try {
            file_put_contents($tmp->path . '/001_ok.sql', 'CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL); CREATE TABLE a (id INTEGER);');
            file_put_contents($tmp->path . '/002_broken.sql', 'CREATE TABLE b (id INTEGER); THIS IS NOT SQL;');

            $db = Database::memory();
            $migrator = new Migrator($db, $tmp->path, new FrozenClock());

            try {
                $migrator->migrate();
                self::fail('Expected the broken migration to fail.');
            } catch (PDOException) {
                // expected
            }

            self::assertSame([1], array_map('intval', array_column($db->fetchAll('SELECT version FROM schema_migrations'), 'version')));
            self::assertNull($db->fetchValue("SELECT name FROM sqlite_master WHERE name = 'b'"), 'Partial migration must be rolled back');
            self::assertFalse($db->inTransaction());
        } finally {
            $tmp->remove();
        }
    }

    public function testMigrationsAreAppliedInVersionOrder(): void
    {
        $tmp = new TempDir();
        try {
            file_put_contents($tmp->path . '/010_c.sql', 'CREATE TABLE c (id INTEGER);');
            file_put_contents($tmp->path . '/002_b.sql', 'CREATE TABLE b (id INTEGER);');
            file_put_contents($tmp->path . '/001_a.sql', 'CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL);');

            $migrator = new Migrator(Database::memory(), $tmp->path, new FrozenClock());

            self::assertSame([1, 2, 10], $migrator->migrate());
        } finally {
            $tmp->remove();
        }
    }

    public function testRejectsInvalidMigrationFileNames(): void
    {
        $tmp = new TempDir();
        try {
            file_put_contents($tmp->path . '/init.sql', 'SELECT 1;');

            $this->expectException(RuntimeException::class);
            (new Migrator(Database::memory(), $tmp->path, new FrozenClock()))->migrate();
        } finally {
            $tmp->remove();
        }
    }

    public function testNestedTransactionsRollBackOnlyTheInnerPart(): void
    {
        $db = $this->migratedDb();

        $db->transaction(function () use ($db): void {
            $db->execute("INSERT INTO maintenance (task, last_run_at) VALUES ('outer', 'x')");
            try {
                $db->transaction(function () use ($db): void {
                    $db->execute("INSERT INTO maintenance (task, last_run_at) VALUES ('inner', 'x')");
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
                // swallowed on purpose
            }
        });

        self::assertSame(['outer'], array_column($db->fetchAll('SELECT task FROM maintenance'), 'task'));
    }

    private function migratedDb(): Database
    {
        $db = Database::memory();
        (new Migrator($db, $this->migrations, new FrozenClock()))->migrate();

        return $db;
    }
}
