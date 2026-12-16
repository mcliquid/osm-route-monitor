<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;

/**
 * Raw-SQL row factories for schema tests (repositories do not exist yet in this step).
 */
final class DbFixtures
{
    public static function insertRoute(Database $db, ?string $deletedAt = null): int
    {
        $db->execute(
            'INSERT INTO routes (name, gpx_path, gpx_sha256, gpx_original_name, gpx_geometry, gpx_length_m, bbox, created_at, updated_at, deleted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            ['Testroute', 'gpx/1/abc.gpx', 'abc', 'test.gpx', '', 1000.0, '[0,0,1,1]', '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z', $deletedAt],
        );

        return $db->lastInsertId();
    }

    public static function insertWaypointSet(Database $db, int $routeId, int $version = 1): int
    {
        $db->execute(
            "INSERT INTO waypoint_sets (route_id, version, source, waypoints, created_at) VALUES (?, ?, 'auto', '[]', '2027-01-15T12:00:00Z')",
            [$routeId, $version],
        );

        return $db->lastInsertId();
    }

    public static function insertReference(Database $db, int $routeId, int $waypointSetId, string $status, ?string $confirmedAt): int
    {
        $db->execute(
            "INSERT INTO reference_routes
                (route_id, waypoint_set_id, status, geometry, length_m, chunks, way_segments, waypoint_snaps, gpx_divergence,
                 engine_version, profile, created_at, confirmed_at)
             VALUES (?, ?, ?, 'geom', 1000.0, '[]', '[]', '[]', '[]', 'BRouter-1.7', 'fastbike', '2027-01-15T12:00:00Z', ?)",
            [$routeId, $waypointSetId, $status, $confirmedAt],
        );

        return $db->lastInsertId();
    }

    public static function insertRun(Database $db, int $routeId, int $waypointSetId, string $status): int
    {
        $db->execute(
            "INSERT INTO check_runs (route_id, waypoint_set_id, trigger, status, queued_at) VALUES (?, ?, 'manual', ?, '2027-01-15T12:00:00Z')",
            [$routeId, $waypointSetId, $status],
        );

        return $db->lastInsertId();
    }
}
