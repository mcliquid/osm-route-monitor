<?php

declare(strict_types=1);

namespace App\Repository;

use App\Attribution\Candidate;
use App\Db\Database;

/**
 * Attributions per deviation and their candidate objects (tables attributions, candidate_objects).
 */
final class AttributionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return int|null id of the new row; null if the deviation already has one (idempotent) */
    public function insertIfMissing(int $deviationId, string $status, string $t1, string $t2, string $bboxJson, string $queryHash, ?string $error = null): ?int
    {
        $inserted = $this->db->execute(
            'INSERT INTO attributions (deviation_id, status, t1, t2, bbox, query_hash, error_message) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(deviation_id) DO NOTHING',
            [$deviationId, $status, $t1, $t2, $bboxJson, $queryHash, $error],
        );

        return $inserted > 0 ? $this->db->lastInsertId() : null;
    }

    public function find(int $id): ?AttributionRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM attributions WHERE id = ?', [$id]);

        return $row === null ? null : AttributionRecord::fromRow($row);
    }

    public function forDeviation(int $deviationId): ?AttributionRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM attributions WHERE deviation_id = ?', [$deviationId]);

        return $row === null ? null : AttributionRecord::fromRow($row);
    }

    /** Next pending attribution of the run's deviations whose retry time has come. */
    public function nextPending(int $runId, string $nowIso): ?AttributionRecord
    {
        $row = $this->db->fetchOne(
            "SELECT a.* FROM attributions a JOIN deviations d ON d.id = a.deviation_id
             WHERE d.run_id = ? AND a.status = 'pending' AND (a.next_attempt_at IS NULL OR a.next_attempt_at <= ?)
             ORDER BY a.id LIMIT 1",
            [$runId, $nowIso],
        );

        return $row === null ? null : AttributionRecord::fromRow($row);
    }

    public function pendingCount(int $runId): int
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM attributions a JOIN deviations d ON d.id = a.deviation_id WHERE d.run_id = ? AND a.status = 'pending'",
            [$runId],
        );
    }

    /** A finished attribution with the same query (bbox + T1 + T2) whose candidates can be reused. */
    public function doneWithHash(string $queryHash, int $exceptId): ?AttributionRecord
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM attributions WHERE query_hash = ? AND status = 'done' AND id <> ? ORDER BY id DESC LIMIT 1",
            [$queryHash, $exceptId],
        );

        return $row === null ? null : AttributionRecord::fromRow($row);
    }

    public function markFetched(int $id, string $nowIso): void
    {
        $this->db->execute('UPDATE attributions SET fetched_at = ?, next_attempt_at = NULL, error_message = NULL WHERE id = ?', [$nowIso, $id]);
    }

    public function finish(int $id, string $status, ?string $error = null): void
    {
        $this->db->execute(
            'UPDATE attributions SET status = ?, next_attempt_at = NULL, error_message = COALESCE(?, error_message) WHERE id = ?',
            [$status, $error === null ? null : mb_substr($error, 0, 500), $id],
        );
    }

    public function retryLater(int $id, int $attempts, string $nextAttemptAt, string $error): void
    {
        $this->db->execute(
            'UPDATE attributions SET attempts = ?, next_attempt_at = ?, error_message = ? WHERE id = ?',
            [$attempts, $nextAttemptAt, mb_substr($error, 0, 500), $id],
        );
    }

    public function defer(int $id, string $nextAttemptAt): void
    {
        $this->db->execute('UPDATE attributions SET next_attempt_at = ? WHERE id = ?', [$nextAttemptAt, $id]);
    }

    /** @return int number of attributions given up */
    public function failPending(int $runId, string $message): int
    {
        return $this->db->execute(
            "UPDATE attributions SET status = 'failed', next_attempt_at = NULL, error_message = ?
             WHERE status = 'pending' AND deviation_id IN (SELECT id FROM deviations WHERE run_id = ?)",
            [$message, $runId],
        );
    }

    public function insertCandidate(int $attributionId, Candidate $c): void
    {
        $change = $c->change;
        $this->db->execute(
            'INSERT INTO candidate_objects (attribution_id, osm_type, osm_id, action, old_version, new_version, changeset_id, osm_user,
                changed_at, tag_diff, geometry_changed, old_geometry, new_geometry, distance_m, score, reasons)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $attributionId,
                $change->type,
                $change->id,
                $change->action,
                $change->oldVersion,
                $change->newVersion,
                $change->changeset,
                $change->user,
                $change->timestamp,
                Row::encode($c->tagDiff),
                $c->geometryChanged ? 1 : 0,
                $change->encodedOldGeometry(),
                $change->encodedNewGeometry(),
                round($c->distanceM, 1),
                round($c->score, 3),
                Row::encode($c->reasons),
            ],
        );
    }

    public function copyCandidates(int $fromAttributionId, int $toAttributionId): void
    {
        $this->db->execute(
            'INSERT INTO candidate_objects (attribution_id, osm_type, osm_id, action, old_version, new_version, changeset_id, osm_user,
                changed_at, tag_diff, geometry_changed, old_geometry, new_geometry, distance_m, score, reasons)
             SELECT ?, osm_type, osm_id, action, old_version, new_version, changeset_id, osm_user,
                changed_at, tag_diff, geometry_changed, old_geometry, new_geometry, distance_m, score, reasons
             FROM candidate_objects WHERE attribution_id = ?',
            [$toAttributionId, $fromAttributionId],
        );
    }

    public function deleteCandidates(int $attributionId): void
    {
        $this->db->execute('DELETE FROM candidate_objects WHERE attribution_id = ?', [$attributionId]);
    }

    /** @return list<CandidateRecord> best first */
    public function candidates(int $attributionId): array
    {
        return array_map(
            static fn (array $row): CandidateRecord => CandidateRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM candidate_objects WHERE attribution_id = ? ORDER BY score DESC, id', [$attributionId]),
        );
    }
}
