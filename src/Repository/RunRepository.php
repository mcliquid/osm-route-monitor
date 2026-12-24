<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use PDOException;

/**
 * Check runs and setup runs (table runs).
 */
final class RunRepository
{
    private const ACTIVE = "'waiting','running'";
    private const IN_PROGRESS = "'running'";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Encoded polyline of the most recent fully routed completed check (AUDIT-004).
     * Partial runs and runs with routing failures on chunks are excluded.
     */
    public function latestGeometry(int $routeId): ?string
    {
        $value = $this->db->fetchValue(
            "SELECT json_extract(summary, '$.geometry') FROM runs
             WHERE route_id = ? AND status = 'completed' AND kind = 'check'
               AND COALESCE(json_extract(summary, '$.partial'), 0) IN (0, 'false', false)
               AND COALESCE(json_extract(summary, '$.coverage_complete'), 1) IN (1, 'true', true)
             ORDER BY id DESC LIMIT 1",
            [$routeId],
        );

        return is_string($value) && $value !== '' && $value !== 'null' ? trim($value, '"') : null;
    }

    /**
     * @param array<string,mixed> $summary
     * @throws RunAlreadyActive if the route already has an active run
     */
    public function insert(
        int $routeId,
        ?int $referenceId,
        string $kind,
        string $trigger,
        string $waypointsJson,
        string $nowIso,
        array $summary = [],
    ): int {
        try {
            $this->db->execute(
                "INSERT INTO runs (route_id, reference_id, kind, trigger, waypoints, status, queued_at, summary)
                 VALUES (?, ?, ?, ?, ?, 'waiting', ?, ?)",
                [$routeId, $referenceId, $kind, $trigger, $waypointsJson, $nowIso, Row::encode($summary)],
            );
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE') || $e->getCode() === '23000') {
                throw new RunAlreadyActive('A run is already active for route ' . $routeId, 0, $e);
            }
            throw $e;
        }

        return $this->db->lastInsertId();
    }

    public function find(int $id): ?RunRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM runs WHERE id = ?', [$id]);

        return $row === null ? null : RunRecord::fromRow($row);
    }

    /** Oldest run that is already being worked on. */
    public function nextInProgress(): ?RunRecord
    {
        return $this->nextInProgressExcept([]);
    }

    /**
     * Oldest in-progress run whose id is not in $exclude.
     *
     * @param list<int> $exclude
     */
    public function nextInProgressExcept(array $exclude): ?RunRecord
    {
        if ($exclude === []) {
            $row = $this->db->fetchOne('SELECT * FROM runs WHERE status IN (' . self::IN_PROGRESS . ') ORDER BY started_at, id LIMIT 1');
        } else {
            $row = $this->db->fetchOne(
                'SELECT * FROM runs WHERE status IN (' . self::IN_PROGRESS . ') AND id NOT IN ('
                . implode(',', array_fill(0, count($exclude), '?')) . ') ORDER BY started_at, id LIMIT 1',
                $exclude,
            );
        }

        return $row === null ? null : RunRecord::fromRow($row);
    }

    /** Oldest queued run; runs started by the user (manual, recheck, setup) come before scheduled ones. */
    public function nextQueued(): ?RunRecord
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM runs WHERE status = 'waiting'
             ORDER BY CASE trigger WHEN 'scheduled' THEN 1 ELSE 0 END, queued_at, id LIMIT 1",
        );

        return $row === null ? null : RunRecord::fromRow($row);
    }

    public function activeForRoute(int $routeId): ?RunRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM runs WHERE route_id = ? AND status IN (' . self::ACTIVE . ') LIMIT 1', [$routeId]);

        return $row === null ? null : RunRecord::fromRow($row);
    }

    public function countInStates(string ...$states): int
    {
        if ($states === []) {
            return 0;
        }

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM runs WHERE status IN (' . implode(',', array_fill(0, count($states), '?')) . ')',
            $states,
        );
    }

    public function markStarted(int $id, string $status, string $nowIso): void
    {
        $this->tryAdvanceStatus($id, 'waiting', $status, $nowIso);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->execute('UPDATE runs SET status = ? WHERE id = ?', [$status, $id]);
    }

    /** Conditional status transition; returns whether the row was updated (AUDIT-003). */
    public function tryAdvanceStatus(int $id, string $expectedStatus, string $newStatus, ?string $nowIso = null): bool
    {
        if ($nowIso !== null) {
            return $this->db->execute(
                'UPDATE runs SET status = ?, started_at = COALESCE(started_at, ?) WHERE id = ? AND status = ?',
                [$newStatus, $nowIso, $id, $expectedStatus],
            ) > 0;
        }

        return $this->db->execute(
            'UPDATE runs SET status = ? WHERE id = ? AND status = ?',
            [$newStatus, $id, $expectedStatus],
        ) > 0;
    }

    public function isActive(int $id): bool
    {
        $value = $this->db->fetchValue(
            'SELECT 1 FROM runs WHERE id = ? AND status IN (' . self::ACTIVE . ') LIMIT 1',
            [$id],
        );

        return $value !== null;
    }

    public function setProbe(int $id, ?string $profileHash): void
    {
        if ($profileHash === null || $profileHash === '') {
            return;
        }
        $this->db->execute('UPDATE runs SET profile_hash = ? WHERE id = ?', [$profileHash, $id]);
    }

    public function setWaypointsAndPass(int $id, string $waypointsJson, int $pass): void
    {
        $this->db->execute('UPDATE runs SET waypoints = ?, pass = ? WHERE id = ?', [$waypointsJson, $pass, $id]);
    }

    public function lastManualTriggerAt(int $routeId): ?string
    {
        $value = $this->db->fetchValue(
            "SELECT queued_at FROM runs WHERE route_id = ? AND trigger IN ('manual','recheck') ORDER BY queued_at DESC LIMIT 1",
            [$routeId],
        );

        return is_string($value) ? $value : null;
    }

    public function countManualTriggersForRouteSince(int $routeId, string $sinceIso): int
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM runs WHERE route_id = ? AND trigger IN ('manual','recheck') AND queued_at >= ?",
            [$routeId, $sinceIso],
        );
    }

    public function countManualTriggersSince(string $sinceIso): int
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM runs WHERE trigger IN ('manual','recheck') AND queued_at >= ?",
            [$sinceIso],
        );
    }

    public function setChunkCounts(int $id, int $total, int $done): void
    {
        $this->db->execute('UPDATE runs SET chunks_total = ?, chunks_done = ? WHERE id = ?', [$total, $done, $id]);
    }

    public function setEngineVersion(int $id, string $engineVersion): void
    {
        $this->db->execute('UPDATE runs SET engine_version = ? WHERE id = ?', [$engineVersion, $id]);
    }

    public function setWaypoints(int $id, string $waypointsJson): void
    {
        $this->db->execute('UPDATE runs SET waypoints = ? WHERE id = ?', [$waypointsJson, $id]);
    }

  public function saveResult(int $id, ?string $geometry, float $lengthM, string $snapsJson, string $engineVersion, ?string $outcome): void
    {
        $run = $this->find($id);
        $summary = $run?->summary ?? [];
        if ($geometry !== null) {
            $summary['geometry'] = $geometry;
        }
        $summary['length_m'] = $lengthM;
        $summary['waypoint_snaps'] = $snapsJson;
        $this->db->execute(
            'UPDATE runs SET engine_version = ?, outcome = ?, summary = ? WHERE id = ?',
            [$engineVersion, $outcome, Row::encode($summary), $id],
        );
    }

    /** @param array<array-key,mixed> $summary */
    public function setSummary(int $id, array $summary): void
    {
        $this->db->execute('UPDATE runs SET summary = ? WHERE id = ?', [Row::encode($summary), $id]);
    }

    public function finish(int $id, string $status, string $nowIso, ?string $errorClass = null, ?string $errorMessage = null): void
    {
        unset($errorClass);
        $this->db->execute(
            'UPDATE runs SET status = ?, finished_at = ?, error_message = COALESCE(?, error_message) WHERE id = ?',
            [$status, $nowIso, $errorMessage === null ? null : mb_substr($errorMessage, 0, 500), $id],
        );
    }

    public function bumpLocalAttempts(int $id): int
    {
        $this->db->execute('UPDATE runs SET local_attempts = local_attempts + 1 WHERE id = ?', [$id]);
        $run = $this->find($id);

        return $run?->localAttempts ?? 0;
    }

    /** @return list<RunRecord> newest first */
    public function forRoute(int $routeId, int $limit = 50): array
    {
        return $this->records('SELECT * FROM runs WHERE route_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$routeId]);
    }

    /**
     * Completed check runs (not setup) against a reference, newest first.
     *
     * @return list<RunRecord>
     */
    public function completedChecks(int $routeId, int $referenceId, ?int $beforeRunId = null, int $limit = 20): array
    {
        return $this->records(
            "SELECT * FROM runs WHERE route_id = ? AND reference_id = ? AND status = 'completed' AND kind = 'check' AND id < ?
             ORDER BY id DESC LIMIT " . max(1, $limit),
            [$routeId, $referenceId, $beforeRunId ?? PHP_INT_MAX],
        );
    }

    /** Number of consecutive failed_technical check runs at the end of the route's history. */
    public function trailingTechnicalFailures(int $routeId): int
    {
        $count = 0;
        $rows = $this->db->fetchAll(
            "SELECT status FROM runs WHERE route_id = ? AND kind = 'check' AND status IN ('completed','failed')
             ORDER BY id DESC LIMIT 20",
            [$routeId],
        );
        foreach ($rows as $row) {
            if ($row['status'] !== 'failed') {
                break;
            }
            $count++;
        }

        return $count;
    }

    /** Most recent setup run of the route. */
    public function latestSetup(int $routeId): ?RunRecord
    {
        $row = $this->db->fetchOne("SELECT * FROM runs WHERE route_id = ? AND kind = 'setup' ORDER BY id DESC LIMIT 1", [$routeId]);

        return $row === null ? null : RunRecord::fromRow($row);
    }

    /**
     * Cancels the route's active check runs (not setup runs); their open chunks are discarded.
     *
     * @return int number of cancelled runs
     */
    public function cancelActiveChecks(int $routeId, string $nowIso): int
    {
        $this->db->execute(
            "DELETE FROM run_chunks WHERE status = 'open'
               AND run_id IN (SELECT id FROM runs WHERE route_id = ? AND kind = 'check' AND status IN (" . self::ACTIVE . '))',
            [$routeId],
        );

        return $this->db->execute(
            "UPDATE runs SET status = 'cancelled', finished_at = ? WHERE route_id = ? AND kind = 'check' AND status IN (" . self::ACTIVE . ')',
            [$nowIso, $routeId],
        );
    }

    public function cancel(int $id, string $nowIso, string $reason): void
    {
        $this->db->execute("DELETE FROM run_chunks WHERE run_id = ? AND status = 'open'", [$id]);
        $this->db->execute(
            "UPDATE runs SET status = 'cancelled', finished_at = ?, error_message = ? WHERE id = ? AND status IN (" . self::ACTIVE . ')',
            [$nowIso, $reason, $id],
        );
    }

    /**
     * Requests (chunk attempts) per run, for the run list.
     *
     * @return array<int,int>
     */
    public function requestCounts(int $routeId): array
    {
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT c.run_id, SUM(c.attempts) AS n FROM run_chunks c JOIN runs r ON r.id = c.run_id WHERE r.route_id = ? GROUP BY c.run_id',
            [$routeId],
        );
        foreach ($rows as $row) {
            $out[Row::int($row, 'run_id')] = Row::int($row, 'n');
        }

        return $out;
    }

    /** Most recent finished check run per route (for the overview). */
    public function lastFinishedCheck(int $routeId): ?RunRecord
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM runs WHERE route_id = ? AND kind = 'check' AND finished_at IS NOT NULL ORDER BY id DESC LIMIT 1",
            [$routeId],
        );

        return $row === null ? null : RunRecord::fromRow($row);
    }

    /**
     * Retention (ARCHITECTURE section 5): geometries of runs finished before $beforeIso are cleared, except for runs
     * that a finding which is not resolved still refers to.
     *
     * @return int number of runs whose geometry was cleared
     */
    public function purgeGeometries(string $beforeIso): int
    {
        $keep = "SELECT first_run_id FROM findings WHERE state <> 'resolved'
                 UNION SELECT last_seen_run_id FROM findings WHERE state <> 'resolved'";
        $this->db->execute(
            "UPDATE run_chunks SET geometry = NULL, way_segments = NULL
             WHERE geometry IS NOT NULL
               AND run_id IN (SELECT id FROM runs WHERE finished_at IS NOT NULL AND finished_at < ? AND kind = 'check')
               AND run_id NOT IN ({$keep})",
            [$beforeIso],
        );

        $rows = $this->db->fetchAll(
            "SELECT id, summary FROM runs WHERE finished_at IS NOT NULL AND finished_at < ? AND kind = 'check' AND id NOT IN ({$keep})",
            [$beforeIso],
        );
        $cleared = 0;
        foreach ($rows as $row) {
            $summary = Row::json($row, 'summary');
            if (!isset($summary['geometry']) && !isset($summary['waypoint_snaps'])) {
                continue;
            }
            unset($summary['geometry'], $summary['waypoint_snaps']);
            $this->db->execute('UPDATE runs SET summary = ? WHERE id = ?', [Row::encode($summary), Row::int($row, 'id')]);
            $cleared++;
        }

        return $cleared;
    }

    /**
     * @param array<int|string,scalar|null> $params
     * @return list<RunRecord>
     */
    private function records(string $sql, array $params = []): array
    {
        return array_map(static fn (array $row): RunRecord => RunRecord::fromRow($row), $this->db->fetchAll($sql, $params));
    }
}
