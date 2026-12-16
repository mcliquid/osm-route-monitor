<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use App\Planning\WaypointPlan;

/**
 * Versioned, immutable waypoint sets (there is no update method on purpose).
 */
final class WaypointSetRepository
{
    public const SOURCES = ['auto', 'refined', 'manual'];

    public function __construct(private readonly Database $db)
    {
    }

    public function insert(int $routeId, string $source, WaypointPlan $plan, string $nowIso): int
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown waypoint set source: ' . $source);
        }
        $version = (int) $this->db->fetchValue('SELECT COALESCE(MAX(version), 0) + 1 FROM waypoint_sets WHERE route_id = ?', [$routeId]);
        $this->db->execute(
            'INSERT INTO waypoint_sets (route_id, version, source, waypoints, created_at) VALUES (?, ?, ?, ?, ?)',
            [$routeId, $version, $source, $plan->toJson(), $nowIso],
        );

        return $this->db->lastInsertId();
    }

    public function find(int $id): ?WaypointSetRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM waypoint_sets WHERE id = ?', [$id]);

        return $row === null ? null : WaypointSetRecord::fromRow($row);
    }
}
