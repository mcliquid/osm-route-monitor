<?php

declare(strict_types=1);

namespace App\Repository;

use App\Planning\WaypointPlan;

final class WaypointSetRecord
{
    public function __construct(
        public readonly int $id,
        public readonly int $routeId,
        public readonly int $version,
        public readonly string $source,
        public readonly WaypointPlan $plan,
        public readonly string $createdAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'route_id'),
            Row::int($row, 'version'),
            Row::string($row, 'source'),
            WaypointPlan::fromJson(Row::string($row, 'waypoints')),
            Row::string($row, 'created_at'),
        );
    }
}
