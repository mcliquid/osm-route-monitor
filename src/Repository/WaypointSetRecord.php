<?php

declare(strict_types=1);

namespace App\Repository;

use App\Planning\WaypointPlan;

final class WaypointSetRecord
{
    public function __construct(
        public readonly int $id,
        public readonly WaypointPlan $plan,
        public readonly int $routeId = 0,
        public readonly int $version = 1,
        public readonly string $source = 'auto',
        public readonly string $createdAt = '',
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            WaypointPlan::fromJson(Row::string($row, 'waypoints')),
            Row::int($row, 'route_id'),
            Row::int($row, 'version'),
            Row::string($row, 'source'),
            Row::string($row, 'created_at'),
        );
    }
}