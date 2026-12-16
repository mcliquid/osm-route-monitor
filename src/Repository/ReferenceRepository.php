<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Reference routes. There is deliberately no method that changes geometry fields
 * (SPECIFICATION section 5.5: no repository offers an UPDATE on confirmed reference geometry).
 * The only updates are status transitions and the confirmation timestamp.
 */
final class ReferenceRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Encoded polyline of the route's current confirmed reference, if any. */
    public function currentGeometry(int $routeId): ?string
    {
        $value = $this->db->fetchValue(
            "SELECT r.geometry FROM routes ro JOIN reference_routes r ON r.id = ro.current_reference_id
             WHERE ro.id = ? AND r.status = 'confirmed'",
            [$routeId],
        );

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function find(int $id): ?ReferenceRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM reference_routes WHERE id = ?', [$id]);

        return $row === null ? null : ReferenceRecord::fromRow($row);
    }

    /** The confirmed reference the route currently points to. */
    public function current(int $routeId): ?ReferenceRecord
    {
        $row = $this->db->fetchOne(
            "SELECT r.* FROM routes ro JOIN reference_routes r ON r.id = ro.current_reference_id
             WHERE ro.id = ? AND r.status = 'confirmed'",
            [$routeId],
        );

        return $row === null ? null : ReferenceRecord::fromRow($row);
    }

    public function latestCandidate(int $routeId): ?ReferenceRecord
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM reference_routes WHERE route_id = ? AND status = 'candidate' ORDER BY id DESC LIMIT 1",
            [$routeId],
        );

        return $row === null ? null : ReferenceRecord::fromRow($row);
    }

    public function insertCandidate(NewReference $r): int
    {
        $this->db->execute(
            "INSERT INTO reference_routes
                (route_id, waypoint_set_id, status, geometry, length_m, chunks, way_segments, waypoint_snaps, gpx_divergence,
                 engine_version, profile, profile_hash, data_timestamp, data_fingerprint, created_run_id, created_at)
             VALUES (?, ?, 'candidate', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $r->routeId, $r->waypointSetId, $r->geometry, $r->lengthM, $r->chunksJson, $r->waySegmentsJson,
                $r->snapsJson, $r->gpxDivergenceJson, $r->engineVersion, $r->profile, $r->profileHash,
                $r->dataTimestamp, $r->dataFingerprint, $r->createdRunId, $r->createdAt,
            ],
        );

        return $this->db->lastInsertId();
    }

    /** Candidates that were never confirmed are discarded when the next setup starts (section 5.5). */
    public function discardCandidates(int $routeId): int
    {
        return $this->db->execute("UPDATE reference_routes SET status = 'discarded' WHERE route_id = ? AND status = 'candidate'", [$routeId]);
    }

    public function markConfirmed(int $id, string $nowIso): void
    {
        $this->db->execute(
            "UPDATE reference_routes SET status = 'confirmed', confirmed_at = ? WHERE id = ? AND status = 'candidate'",
            [$nowIso, $id],
        );
    }

    /** @return int number of references that were superseded */
    public function supersedeConfirmed(int $routeId, int $exceptId): int
    {
        return $this->db->execute(
            "UPDATE reference_routes SET status = 'superseded' WHERE route_id = ? AND status = 'confirmed' AND id <> ?",
            [$routeId, $exceptId],
        );
    }
}
