<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;
use App\Db\Migrator;
use App\Support\FrozenClock;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ReferenceImmutableTest extends TestCase
{
    private Database $db;
    private int $routeId;
    private int $confirmedId;

    protected function setUp(): void
    {
        $this->db = Database::memory();
        (new Migrator($this->db, dirname(__DIR__, 2) . '/migrations', new FrozenClock()))->migrate();

        $this->routeId = DbFixtures::insertRoute($this->db);
        $this->confirmedId = DbFixtures::insertReference($this->db, $this->routeId, '[]', 'confirmed', '2027-01-15T12:00:00Z');
        $this->db->execute('UPDATE routes SET reference_id = ? WHERE id = ?', [$this->confirmedId, $this->routeId]);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function immutableColumns(): array
    {
        return [
            'geometry' => ['geometry', "'changed'"],
            'chunks' => ['chunks', "'[1]'"],
            'way_segments' => ['way_segments', "'[1]'"],
            'length_m' => ['length_m', '2000.0'],
            'waypoints' => ['waypoints', "'[]'"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('immutableColumns')]
    public function testConfirmedReferenceCannotBeChanged(string $column, string $newValue): void
    {
        try {
            $this->db->exec("UPDATE reference_routes SET {$column} = {$newValue} WHERE id = {$this->confirmedId}");
            self::fail('Update of an immutable column must be rejected.');
        } catch (PDOException $e) {
            self::assertStringContainsString('confirmed reference is immutable', $e->getMessage());
        }
    }

    public function testGeometryStaysUnchangedAfterRejectedUpdate(): void
    {
        try {
            $this->db->execute('UPDATE reference_routes SET geometry = ? WHERE id = ?', ['changed', $this->confirmedId]);
        } catch (PDOException) {
            // expected
        }

        self::assertSame('geom', $this->db->fetchValue('SELECT geometry FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testStatusOfConfirmedReferenceMayChangeToSuperseded(): void
    {
        $this->db->execute("UPDATE reference_routes SET status = 'superseded' WHERE id = ?", [$this->confirmedId]);

        self::assertSame('superseded', $this->db->fetchValue('SELECT status FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testConfirmedReferenceCannotBeInsertedDirectly(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('reference must be confirmed from candidate');
        $this->db->execute(
            "INSERT INTO reference_routes (route_id, waypoints, status, geometry, length_m, chunks, way_segments, waypoint_snaps,
                engine_version, profile, created_at, confirmed_at)
             VALUES (?, '[]', 'confirmed', 'x', 1, '[]', '[]', '[]', 'e', 'fastbike', '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z')",
            [$this->routeId],
        );
    }

    public function testReplaceCannotOverwriteConfirmedReferenceRow(): void
    {
        try {
            $this->db->execute(
                "INSERT OR REPLACE INTO reference_routes (id, route_id, waypoints, status, geometry, length_m, chunks, way_segments,
                    waypoint_snaps, engine_version, profile, created_at, confirmed_at)
                 VALUES (?, ?, '[]', 'confirmed', 'evil', 1, '[]', '[]', '[]', 'e', 'fastbike', '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z')",
                [$this->confirmedId, $this->routeId],
            );
            self::fail('REPLACE on a confirmed reference must be rejected.');
        } catch (PDOException) {
            // DELETE (confirmed row) or INSERT (direct confirm) must abort REPLACE.
        }
        self::assertSame('geom', $this->db->fetchValue('SELECT geometry FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testCandidateGeometryMayChange(): void
    {
        $candidateId = DbFixtures::insertReference($this->db, $this->routeId, '[]', 'candidate', null);

        $this->db->execute("UPDATE reference_routes SET geometry = 'new' WHERE id = ?", [$candidateId]);

        self::assertSame('new', $this->db->fetchValue('SELECT geometry FROM reference_routes WHERE id = ?', [$candidateId]));
    }

    public function testConfirmedReferenceCannotBeDeletedDirectly(): void
    {
        try {
            $this->db->execute('DELETE FROM reference_routes WHERE id = ?', [$this->confirmedId]);
            self::fail('Deleting a confirmed reference must be rejected.');
        } catch (PDOException $e) {
            self::assertStringContainsString('confirmed reference cannot be deleted', $e->getMessage());
        }
        self::assertSame(1, $this->db->fetchValue('SELECT COUNT(*) FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testSupersededReferenceMayBeDeletedDirectly(): void
    {
        $this->db->execute("UPDATE reference_routes SET status = 'superseded' WHERE id = ?", [$this->confirmedId]);
        $this->db->execute('UPDATE routes SET reference_id = NULL WHERE id = ?', [$this->routeId]);

        $this->db->execute('DELETE FROM reference_routes WHERE id = ?', [$this->confirmedId]);

        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testRouteCannotBePurgedWithoutSoftDelete(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('route must be soft-deleted before purge');
        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);
    }

    public function testSoftDeletedRouteCanBePurgedWithCascade(): void
    {
        $this->db->execute("UPDATE routes SET deleted_at = '2027-01-16T00:00:00Z', status = 'paused' WHERE id = ?", [$this->routeId]);

        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);

        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM reference_routes'));
    }

    public function testPurgeCascadeWithRunsAndFindings(): void
    {
        $runId = DbFixtures::insertRun($this->db, $this->routeId, '[]', 'check', 'manual', 'completed');
        $this->db->execute(
            "INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m,
                ref_geometry, cur_geometry, fingerprint, first_run_id, last_seen_run_id, created_at, updated_at)
             VALUES (?, ?, 'detour', 'open', 'major', 'T', 0, 100, '', '', 'fp', ?, ?, '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z')",
            [$this->routeId, $this->confirmedId, $runId, $runId],
        );
        $this->db->execute("UPDATE routes SET deleted_at = '2027-01-16T00:00:00Z' WHERE id = ?", [$this->routeId]);
        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);

        foreach (['routes', 'reference_routes', 'runs', 'findings'] as $table) {
            self::assertSame(0, $this->db->fetchValue("SELECT COUNT(*) FROM {$table}"));
        }
    }
}