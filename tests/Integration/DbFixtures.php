<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;

/** Raw-SQL row factories for schema tests. */
final class DbFixtures
{
    public static function insertRoute(Database $db, ?string $deletedAt = null): int
    {
        $db->execute(
            'INSERT INTO routes (name, gpx_original, gpx_sha256, gpx_original_name, gpx_geometry, gpx_length_m, bbox, created_at, updated_at, deleted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                'Testroute',
                'gpx-bytes',
                'abc',
                'test.gpx',
                '',
                1000.0,
                '[0,0,1,1]',
                '2027-01-15T12:00:00Z',
                '2027-01-15T12:00:00Z',
                $deletedAt,
            ],
        );

        return $db->lastInsertId();
    }

    public static function insertReference(Database $db, int $routeId, string $waypointsJson, string $status, ?string $confirmedAt): int
    {
        $db->execute(
            "INSERT INTO reference_routes
                (route_id, waypoints, status, geometry, length_m, chunks, way_segments, waypoint_snaps, gpx_divergence,
                 engine_version, profile, created_at)
             VALUES (?, ?, 'candidate', 'geom', 1000.0, '[]', '[]', '[]', '[]', 'BRouter-1.7', 'fastbike', '2027-01-15T12:00:00Z')",
            [$routeId, $waypointsJson],
        );
        $id = $db->lastInsertId();
        if ($status === 'confirmed' && $confirmedAt !== null) {
            $db->execute(
                "UPDATE reference_routes SET status = 'confirmed', confirmed_at = ? WHERE id = ?",
                [$confirmedAt, $id],
            );
        } elseif ($status !== 'candidate') {
            $db->execute('UPDATE reference_routes SET status = ? WHERE id = ?', [$status, $id]);
        }

        return $id;
    }

    public static function insertRun(Database $db, int $routeId, string $waypointsJson, string $kind, string $trigger, string $status): int
    {
        $db->execute(
            "INSERT INTO runs (route_id, kind, trigger, waypoints, status, queued_at) VALUES (?, ?, ?, ?, ?, '2027-01-15T12:00:00Z')",
            [$routeId, $kind, $trigger, $waypointsJson, $status],
        );

        return $db->lastInsertId();
    }
}