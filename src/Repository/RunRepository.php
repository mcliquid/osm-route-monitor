<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use PDOException;

/**
 * Check runs and setup runs (table check_runs).
 */
final class RunRepository
{
    private const ACTIVE = "'queued','probing','routing','comparing','attributing'";
    private const IN_PROGRESS = "'probing','routing','comparing','attributing'";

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
            "SELECT geometry FROM check_runs WHERE route_id = ? AND status = 'completed' AND trigger <> 'setup'
               AND geometry IS NOT NULL AND geometry <> ''
               AND json_extract(summary, '$.partial') IS NOT TRUE
               AND json_extract(summary, '$.coverage_complete') = 1
               AND (outcome IS NULL OR outcome NOT IN ('routing_failure'))
             ORDER BY id DESC LIMIT 1",
            [$routeId],
        );

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string,mixed> $summary
     * @throws RunAlreadyActive if the route already has an active run
     */
    public function insert(int $routeId, ?int $referenceId, int $waypointSetId, string $trigger, string $nowIso, array $summary = []): int
    {
        try {
            $this->db->execute(
                "INSERT INTO check_runs (route_id, reference_id, waypoint_set_id, trigger, status, queued_at, summary)
                 VALUES (?, ?, ?, ?, 'queued', ?, ?)",
                [$routeId, $referenceId, $waypointSetId, $trigger, $nowIso, Row::encode($summary)],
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
        $row = $this->db->fetchOne('SELECT * FROM check_runs WHERE id = ?', [$id]);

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
            $row = $this->db->fetchOne('SELECT * FROM check_runs WHERE status IN (' . self::IN_PROGRESS . ') ORDER BY started_at, id LIMIT 1');
        } else {
            $row = $this->db->fetchOne(
                'SELECT * FROM check_runs WHERE status IN (' . self::IN_PROGRESS . ') AND id NOT IN ('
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
            "SELECT * FROM check_runs WHERE status = 'queued'
             ORDER BY CASE trigger WHEN 'scheduled' THEN 1 ELSE 0 END, queued_at, id LIMIT 1",
        );

        return $row === null ? null : RunRecord::fromRow($row);
    }

    public function activeForRoute(int $routeId): ?RunRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM check_runs WHERE route_id = ? AND status IN (' . self::ACTIVE . ') LIMIT 1', [$routeId]);

        return $row === null ? null : RunRecord::fromRow($row);
    }

    public function countInStates(string ...$states): int
    {
        if ($states === []) {
            return 0;
        }

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM check_runs WHERE status IN (' . implode(',', array_fill(0, count($states), '?')) . ')',
            $states,
        );
    }

    public function markStarted(int $id, string $status, string $nowIso): void
    {
        $this->tryAdvanceStatus($id, 'queued', $status, $nowIso);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->execute('UPDATE check_runs SET status = ? WHERE id = ?', [$status, $id]);
    }

    /** Conditional status transition; returns whether the row was updated (AUDIT-003). */
    public function tryAdvanceStatus(int $id, string $expectedStatus, string $newStatus, ?string $nowIso = null): bool
    {
        if ($nowIso !== null) {
            return $this->db->execute(
                'UPDATE check_runs SET status = ?, started_at = COALESCE(started_at, ?) WHERE id = ? AND status = ?',
                [$newStatus, $nowIso, $id, $expectedStatus],
            ) > 0;
        }

        return $this->db->execute(
            'UPDATE check_runs SET status = ? WHERE id = ? AND status = ?',
            [$newStatus, $id, $expectedStatus],
        ) > 0;
    }

    public function isActive(int $id): bool
    {
        $value = $this->db->fetchValue(
            'SELECT 1 FROM check_runs WHERE id = ? AND status IN (' . self::ACTIVE . ') LIMIT 1',
            [$id],
        );

        return $value !== null;
    }

    public function setProbe(int $id, ?string $dataTimestamp, ?string $fingerprint, ?string $profileHash): void
    {
        $this->db->execute(
            'UPDATE check_runs SET data_timestamp = ?, data_fingerprint = ?, profile_hash = ? WHERE id = ?',
            [$dataTimestamp, $fingerprint, $profileHash, $id],
        );
    }

    public function setChunkCounts(int $id, int $total, int $done): void
    {
        $this->db->execute('UPDATE check_runs SET chunks_total = ?, chunks_done = ? WHERE id = ?', [$total, $done, $id]);
    }

    public function setEngineVersion(int $id, string $engineVersion): void
    {
        $this->db->execute('UPDATE check_runs SET engine_version = ? WHERE id = ?', [$engineVersion, $id]);
    }

    public function setWaypointSet(int $id, int $waypointSetId): void
    {
        $this->db->execute('UPDATE check_runs SET waypoint_set_id = ? WHERE id = ?', [$waypointSetId, $id]);
    }

    public function saveResult(int $id, ?string $geometry, float $lengthM, string $snapsJson, string $engineVersion, ?string $outcome): void
    {
        $this->db->execute(
            'UPDATE check_runs SET geometry = ?, length_m = ?, waypoint_snaps = ?, engine_version = ?, outcome = ? WHERE id = ?',
            [$geometry, $lengthM, $snapsJson, $engineVersion, $outcome, $id],
        );
    }

    /** @param array<array-key,mixed> $summary */
    public function setSummary(int $id, array $summary): void
    {
        $this->db->execute('UPDATE check_runs SET summary = ? WHERE id = ?', [Row::encode($summary), $id]);
    }

    public function finish(int $id, string $status, string $nowIso, ?string $errorClass = null, ?string $errorMessage = null): void
    {
        $this->db->execute(
            'UPDATE check_runs SET status = ?, finished_at = ?, error_class = COALESCE(?, error_class), error_message = COALESCE(?, error_message) WHERE id = ?',
            [$status, $nowIso, $errorClass, $errorMessage === null ? null : mb_substr($errorMessage, 0, 500), $id],
        );
    }

    /** @return list<RunRecord> newest first */
    public function forRoute(int $routeId, int $limit = 50): array
    {
        return $this->records('SELECT * FROM check_runs WHERE route_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$routeId]);
    }

    /**
     * Completed check runs (not setup) against a reference, newest first.
     *
     * @return list<RunRecord>
     */
    public function completedChecks(int $routeId, int $referenceId, ?int $beforeRunId = null, int $limit = 20): array
    {
        return $this->records(
            "SELECT * FROM check_runs WHERE route_id = ? AND reference_id = ? AND status = 'completed' AND trigger <> 'setup' AND id < ?
             ORDER BY id DESC LIMIT " . max(1, $limit),
            [$routeId, $referenceId, $beforeRunId ?? PHP_INT_MAX],
        );
    }

    /** Number of consecutive failed_technical check runs at the end of the route's history. */
    public function trailingTechnicalFailures(int $routeId): int
    {
        $count = 0;
        $rows = $this->db->fetchAll(
            "SELECT status FROM check_runs WHERE route_id = ? AND trigger <> 'setup' AND status IN ('completed','skipped_unchanged','failed_technical')
             ORDER BY id DESC LIMIT 20",
            [$routeId],
        );
        foreach ($rows as $row) {
            if ($row['status'] !== 'failed_technical') {
                break;
            }
            $count++;
        }

        return $count;
    }

    /** Most recent setup run of the route. */
    public function latestSetup(int $routeId): ?RunRecord
    {
        $row = $this->db->fetchOne("SELECT * FROM check_runs WHERE route_id = ? AND trigger = 'setup' ORDER BY id DESC LIMIT 1", [$routeId]);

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
            "DELETE FROM check_chunks WHERE status = 'pending'
               AND run_id IN (SELECT id FROM check_runs WHERE route_id = ? AND trigger <> 'setup' AND status IN (" . self::ACTIVE . '))',
            [$routeId],
        );

        return $this->db->execute(
            "UPDATE check_runs SET status = 'cancelled', finished_at = ? WHERE route_id = ? AND trigger <> 'setup' AND status IN (" . self::ACTIVE . ')',
            [$nowIso, $routeId],
        );
    }

    public function cancel(int $id, string $nowIso, string $reason): void
    {
        $this->db->execute("DELETE FROM check_chunks WHERE run_id = ? AND status = 'pending'", [$id]);
        $this->db->execute(
            "UPDATE check_runs SET status = 'cancelled', finished_at = ?, error_message = ? WHERE id = ? AND status IN (" . self::ACTIVE . ')',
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
            'SELECT c.run_id, SUM(c.attempts) AS n FROM check_chunks c JOIN check_runs r ON r.id = c.run_id WHERE r.route_id = ? GROUP BY c.run_id',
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
            "SELECT * FROM check_runs WHERE route_id = ? AND trigger <> 'setup' AND finished_at IS NOT NULL ORDER BY id DESC LIMIT 1",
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
            "UPDATE check_chunks SET geometry = NULL, way_segments = NULL
             WHERE geometry IS NOT NULL
               AND run_id IN (SELECT id FROM check_runs WHERE finished_at IS NOT NULL AND finished_at < ? AND trigger <> 'setup')
               AND run_id NOT IN ({$keep})",
            [$beforeIso],
        );

        return $this->db->execute(
            "UPDATE check_runs SET geometry = NULL, waypoint_snaps = NULL
             WHERE geometry IS NOT NULL AND finished_at IS NOT NULL AND finished_at < ? AND trigger <> 'setup' AND id NOT IN ({$keep})",
            [$beforeIso],
        );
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
