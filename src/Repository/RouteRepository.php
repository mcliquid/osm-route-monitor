<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Persistence for routes. Nothing here touches reference geometry (confirmed references are immutable).
 */
final class RouteRepository
{
    /** Run states that count as "active" (see uq_runs_active in the schema). */
    private const ACTIVE_RUN_STATES = "'queued','probing','routing','comparing','attributing'";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Insert a draft route. gpx_path is NOT NULL but depends on the new id, so it is a placeholder until
     * updateGpxPath() is called in the same transaction.
     */
    public function insert(NewRoute $route): int
    {
        $this->db->execute(
            "INSERT INTO routes (name, description, status, profile, check_interval_days, gpx_path, gpx_sha256,
                gpx_original_name, gpx_geometry, gpx_length_m, is_loop, bbox, created_at, updated_at)
             VALUES (?, ?, 'draft', ?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $route->name,
                $route->description,
                $route->profile,
                $route->checkIntervalDays,
                $route->gpxSha256,
                $route->gpxOriginalName,
                $route->gpxGeometry,
                $route->gpxLengthM,
                $route->isLoop ? 1 : 0,
                $route->bboxJson,
                $route->createdAt,
                $route->createdAt,
            ],
        );

        return $this->db->lastInsertId();
    }

    public function updateGpxPath(int $id, string $path): void
    {
        $this->db->execute('UPDATE routes SET gpx_path = ? WHERE id = ?', [$path, $id]);
    }

    public function find(int $id): ?RouteRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM routes WHERE id = ?', [$id]);

        return $row === null ? null : RouteRecord::fromRow($row);
    }

    /** @return list<RouteRecord> routes that are not in the trash, oldest first */
    public function listActive(): array
    {
        return $this->records('SELECT * FROM routes WHERE deleted_at IS NULL ORDER BY created_at, id');
    }

    /** @return list<RouteRecord> routes in the trash, most recently deleted first */
    public function listDeleted(): array
    {
        return $this->records('SELECT * FROM routes WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC, id DESC');
    }

    public function updateDetails(int $id, string $name, string $description, int $intervalDays, ?string $nextCheckAt, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE routes SET name = ?, description = ?, check_interval_days = ?, next_check_at = ?, updated_at = ? WHERE id = ?',
            [$name, $description, $intervalDays, $nextCheckAt, $nowIso, $id],
        );
    }

    /** Soft delete: trash flag, status paused, no schedule. */
    public function markDeleted(int $id, string $nowIso): void
    {
        $this->db->execute(
            "UPDATE routes SET deleted_at = ?, status = 'paused', next_check_at = NULL, updated_at = ? WHERE id = ?",
            [$nowIso, $nowIso, $id],
        );
    }

    /** @return int number of runs that were cancelled */
    public function cancelActiveRuns(int $routeId, string $nowIso): int
    {
        return $this->db->execute(
            "UPDATE check_runs SET status = 'cancelled', finished_at = ? WHERE route_id = ? AND status IN (" . self::ACTIVE_RUN_STATES . ')',
            [$nowIso, $routeId],
        );
    }

    public function markRestored(int $id, string $status, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE routes SET deleted_at = NULL, status = ?, updated_at = ? WHERE id = ?',
            [$status, $nowIso, $id],
        );
    }

    public function setStatus(int $id, string $status, string $nowIso): void
    {
        $this->db->execute('UPDATE routes SET status = ?, updated_at = ? WHERE id = ?', [$status, $nowIso, $id]);
    }

    /** A confirmed reference makes the route active (SPECIFICATION section 5.5). */
    public function activate(int $id, int $referenceId, string $nextCheckAt, string $nowIso): void
    {
        $this->db->execute(
            "UPDATE routes SET status = 'active', current_reference_id = ?, next_check_at = ?, updated_at = ? WHERE id = ?",
            [$referenceId, $nextCheckAt, $nowIso, $id],
        );
    }

    public function setSchedule(int $id, ?string $lastCheckAt, ?string $nextCheckAt, ?int $lastRunId): void
    {
        $this->db->execute(
            'UPDATE routes SET last_check_at = COALESCE(?, last_check_at), next_check_at = ?, last_run_id = COALESCE(?, last_run_id) WHERE id = ?',
            [$lastCheckAt, $nextCheckAt, $lastRunId, $id],
        );
    }

    public function setStatusAndNextCheck(int $id, string $status, ?string $nextCheckAt, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE routes SET status = ?, next_check_at = ?, updated_at = ? WHERE id = ?',
            [$status, $nextCheckAt, $nowIso, $id],
        );
    }

    /**
     * Active routes whose next check is due and that have no active run, earliest first (SPECIFICATION section 8.1).
     *
     * @return list<RouteRecord>
     */
    public function due(string $nowIso): array
    {
        $records = [];
        $rows = $this->db->fetchAll(
            "SELECT * FROM routes r WHERE r.status = 'active' AND r.deleted_at IS NULL AND r.next_check_at IS NOT NULL AND r.next_check_at <= ?
               AND NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.route_id = r.id AND c.status IN (" . self::ACTIVE_RUN_STATES . '))
             ORDER BY r.next_check_at, r.id',
            [$nowIso],
        );
        foreach ($rows as $row) {
            $records[] = RouteRecord::fromRow($row);
        }

        return $records;
    }

    /** Earliest next_check_at of all active routes (used to skip idle time in simulations and on the dashboard). */
    public function earliestNextCheck(): ?string
    {
        $value = $this->db->fetchValue("SELECT MIN(next_check_at) FROM routes WHERE status = 'active' AND deleted_at IS NULL");

        return is_string($value) ? $value : null;
    }

    /**
     * Permanently delete the row; dependent tables follow by cascade. The database triggers only allow this
     * for routes in the trash.
     */
    public function purge(int $id): void
    {
        $this->db->execute('DELETE FROM routes WHERE id = ?', [$id]);
    }

    /** @return list<RouteRecord> */
    private function records(string $sql): array
    {
        $records = [];
        foreach ($this->db->fetchAll($sql) as $row) {
            $records[] = RouteRecord::fromRow($row);
        }

        return $records;
    }
}
