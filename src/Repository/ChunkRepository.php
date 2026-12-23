<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Routing chunks of a run (table check_chunks). Each chunk is one BRouter request.
 */
final class ChunkRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function insertPending(int $runId, int $index, int $wpFrom, int $wpTo): void
    {
        $this->db->execute(
            "INSERT INTO check_chunks (run_id, chunk_index, wp_from, wp_to, status) VALUES (?, ?, ?, ?, 'pending')",
            [$runId, $index, $wpFrom, $wpTo],
        );
    }

    /** Copies a finished chunk (geometry and way segments) from another run of the same route. */
    public function insertDone(int $runId, int $index, int $wpFrom, int $wpTo, ChunkRecord $from): void
    {
        $this->db->execute(
            "INSERT INTO check_chunks (run_id, chunk_index, wp_from, wp_to, status, attempts, geometry, way_segments, engine_version, duration_ms)
             VALUES (?, ?, ?, ?, 'done', 0, ?, ?, ?, ?)",
            [$runId, $index, $wpFrom, $wpTo, $from->geometry, $from->waySegments, $from->engineVersion, $from->durationMs],
        );
    }

    public function deleteForRun(int $runId): void
    {
        $this->db->execute('DELETE FROM check_chunks WHERE run_id = ?', [$runId]);
    }

    /** @return list<ChunkRecord> ordered by chunk index */
    public function forRun(int $runId): array
    {
        return array_map(
            static fn (array $row): ChunkRecord => ChunkRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM check_chunks WHERE run_id = ? ORDER BY chunk_index', [$runId]),
        );
    }

    /**
     * Next chunk that may be requested now: status pending and retry time reached.
     * A chunk waiting for a retry stays 'pending' (with next_attempt_at and error_class); 'failed_transient'
     * and 'failed_routing' are final.
     */
    public function nextRoutable(int $runId, string $nowIso): ?ChunkRecord
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM check_chunks WHERE run_id = ? AND status = 'pending'
               AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
             ORDER BY chunk_index LIMIT 1",
            [$runId, $nowIso],
        );

        return $row === null ? null : ChunkRecord::fromRow($row);
    }

    /** Increments the attempt counter before the request is sent (crash safety). */
    public function beginAttempt(int $id): void
    {
        $this->db->execute('UPDATE check_chunks SET attempts = attempts + 1 WHERE id = ?', [$id]);
    }

    /** Undo of beginAttempt when the request was never sent (limit reached, circuit open, slice budget). */
    public function undoAttempt(int $id): void
    {
        $this->db->execute('UPDATE check_chunks SET attempts = MAX(attempts - 1, 0) WHERE id = ?', [$id]);
    }

    public function markDone(int $id, string $geometry, string $waySegmentsJson, string $engineVersion, int $durationMs): void
    {
        $this->db->execute(
            "UPDATE check_chunks SET status = 'done', geometry = ?, way_segments = ?, engine_version = ?, duration_ms = ?,
                 next_attempt_at = NULL, http_status = NULL, error_message = NULL, error_class = NULL
             WHERE id = ?",
            [$geometry, $waySegmentsJson, $engineVersion, $durationMs, $id],
        );
    }

    /** Reconcile chunks_done / chunks_total on the parent run from live chunk rows (AUDIT-020). */
    public function syncRunCounts(int $runId): void
    {
        $counts = $this->statusCounts($runId);
        $total = array_sum($counts);
        $this->db->execute(
            'UPDATE check_runs SET chunks_total = ?, chunks_done = ? WHERE id = ?',
            [$total, $counts['done'], $runId],
        );
    }

    public function markFailed(int $id, string $status, string $errorClass, ?int $httpStatus, string $message, ?string $nextAttemptAt): void
    {
        $this->db->execute(
            'UPDATE check_chunks SET status = ?, error_class = ?, http_status = ?, error_message = ?, next_attempt_at = ? WHERE id = ?',
            [$status, $errorClass, $httpStatus, mb_substr($message, 0, 500), $nextAttemptAt, $id],
        );
    }

    public function defer(int $id, ?string $nextAttemptAt): void
    {
        $this->db->execute('UPDATE check_chunks SET next_attempt_at = ? WHERE id = ?', [$nextAttemptAt, $id]);
    }

    /** @return array<string,int> status => count */
    public function statusCounts(int $runId): array
    {
        $counts = ['pending' => 0, 'done' => 0, 'failed_transient' => 0, 'failed_routing' => 0];
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS n FROM check_chunks WHERE run_id = ? GROUP BY status', [$runId]) as $row) {
            $counts[Row::string($row, 'status')] = Row::int($row, 'n');
        }

        return $counts;
    }

    /** Earliest retry time of the run's chunks that still wait for one. */
    public function earliestRetry(int $runId): ?string
    {
        $value = $this->db->fetchValue(
            "SELECT MIN(next_attempt_at) FROM check_chunks WHERE run_id = ? AND status = 'pending' AND next_attempt_at IS NOT NULL",
            [$runId],
        );

        return is_string($value) ? $value : null;
    }

    /** Chunks that wait for a retry are deferred, e.g. until the circuit closes or the daily limit resets. */
    public function deferPending(int $runId, string $nextAttemptAt): void
    {
        $this->db->execute(
            "UPDATE check_chunks SET next_attempt_at = ? WHERE run_id = ? AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at < ?)",
            [$nextAttemptAt, $runId, $nextAttemptAt],
        );
    }
}
