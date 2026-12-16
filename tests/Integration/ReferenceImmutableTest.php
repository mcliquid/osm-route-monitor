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
    private int $setId;
    private int $confirmedId;

    protected function setUp(): void
    {
        $this->db = Database::memory();
        (new Migrator($this->db, dirname(__DIR__, 2) . '/migrations', new FrozenClock()))->migrate();

        $this->routeId = DbFixtures::insertRoute($this->db);
        $this->setId = DbFixtures::insertWaypointSet($this->db, $this->routeId);
        $this->confirmedId = DbFixtures::insertReference($this->db, $this->routeId, $this->setId, 'confirmed', '2027-01-15T12:00:00Z');
    }

    /**
     * T-DB-02: every immutable column of a confirmed reference is protected.
     *
     * @return array<string,array{string,string}>
     */
    public static function immutableColumns(): array
    {
        return [
            'geometry' => ['geometry', "'changed'"],
            'chunks' => ['chunks', "'[1]'"],
            'way_segments' => ['way_segments', "'[1]'"],
            'length_m' => ['length_m', '2000.0'],
            'waypoint_set_id' => ['waypoint_set_id', '(SELECT id FROM waypoint_sets LIMIT 1)'],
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

    public function testStatusAndNoteOfConfirmedReferenceMayChange(): void
    {
        $this->db->execute("UPDATE reference_routes SET status = 'superseded', confirm_note = 'replaced' WHERE id = ?", [$this->confirmedId]);

        self::assertSame('superseded', $this->db->fetchValue('SELECT status FROM reference_routes WHERE id = ?', [$this->confirmedId]));
    }

    public function testCandidateGeometryMayChange(): void
    {
        $candidateId = DbFixtures::insertReference($this->db, $this->routeId, $this->setId, 'candidate', null);

        $this->db->execute("UPDATE reference_routes SET geometry = 'new' WHERE id = ?", [$candidateId]);

        self::assertSame('new', $this->db->fetchValue('SELECT geometry FROM reference_routes WHERE id = ?', [$candidateId]));
    }

    /** T-DB-03 (part 1): confirmed reference cannot be deleted while the route is not soft-deleted. */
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

    public function testSupersededReferenceCannotBeDeletedDirectly(): void
    {
        $this->db->execute("UPDATE reference_routes SET status = 'superseded' WHERE id = ?", [$this->confirmedId]);

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('confirmed reference cannot be deleted');
        $this->db->execute('DELETE FROM reference_routes WHERE id = ?', [$this->confirmedId]);
    }

    public function testRouteCannotBePurgedWithoutSoftDelete(): void
    {
        $this->expectException(PDOException::class);
        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);
    }

    /** T-DB-03 (part 2): with deleted_at set, purging the route cascades to the references. */
    public function testSoftDeletedRouteCanBePurgedWithCascade(): void
    {
        $this->db->execute("UPDATE routes SET deleted_at = '2027-01-16T00:00:00Z', status = 'paused' WHERE id = ?", [$this->routeId]);

        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);

        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM reference_routes'));
        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM waypoint_sets'));
    }

    /** The purge must also work for a route with runs, deviations and findings that reference each other. */
    public function testSoftDeletedRouteWithRunsAndFindingsCanBePurged(): void
    {
        $runId = DbFixtures::insertRun($this->db, $this->routeId, $this->setId, 'completed');
        $this->db->execute(
            "INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m, first_run_id, last_seen_run_id, fingerprint, created_at, updated_at)
             VALUES (?, ?, 'detour', 'open', 'major', 'Umleitung', 100, 200, ?, ?, 'fp', '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z')",
            [$this->routeId, $this->confirmedId, $runId, $runId],
        );
        $findingId = $this->db->lastInsertId();
        $this->db->execute(
            "INSERT INTO deviations (run_id, finding_id, kind, ref_from_m, ref_to_m, ref_length_m, cur_length_m, delta_length_m, max_distance_m, ref_part, cur_part, bbox, ref_waytags, cur_waytags, severity, fingerprint)
             VALUES (?, ?, 'detour', 100, 200, 100, 150, 50, 80, '', '', '[]', '[]', '[]', 'major', 'fp')",
            [$runId, $findingId],
        );
        $this->db->execute('UPDATE findings SET latest_deviation_id = ? WHERE id = ?', [$this->db->lastInsertId(), $findingId]);
        $this->db->execute('UPDATE routes SET current_reference_id = ?, last_run_id = ?, deleted_at = ?, status = ? WHERE id = ?', [$this->confirmedId, $runId, '2027-01-16T00:00:00Z', 'paused', $this->routeId]);

        $this->db->execute('DELETE FROM routes WHERE id = ?', [$this->routeId]);

        foreach (['routes', 'reference_routes', 'check_runs', 'findings', 'deviations', 'waypoint_sets'] as $table) {
            self::assertSame(0, $this->db->fetchValue("SELECT COUNT(*) FROM {$table}"), $table);
        }
    }

    public function testSoftDeletedRouteAllowsDeletingItsReferencesDirectly(): void
    {
        $this->db->execute("UPDATE routes SET deleted_at = '2027-01-16T00:00:00Z' WHERE id = ?", [$this->routeId]);

        $this->db->execute('DELETE FROM reference_routes WHERE id = ?', [$this->confirmedId]);

        self::assertSame(0, $this->db->fetchValue('SELECT COUNT(*) FROM reference_routes'));
    }
}
