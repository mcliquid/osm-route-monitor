<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\LatLon;

/**
 * Where a waypoint lies on the routed geometry (SPECIFICATION section 6.3).
 */
final class WaypointSnap
{
    public function __construct(
        public readonly int $waypointIndex,
        public readonly float $refPosM,
        /** distance between the waypoint and the route; the waypoint-shift detector compares it between runs */
        public readonly float $distanceM,
        /** the point on the route at refPosM */
        public readonly LatLon $point,
        /** false if no route section came within the match radius (the nearest one was used) */
        public readonly bool $matched,
    ) {
    }

    /** @return array{index:int,ref_pos_m:float,distance_m:float,matched:int} */
    public function toArray(): array
    {
        return [
            'index' => $this->waypointIndex,
            'ref_pos_m' => round($this->refPosM, 1),
            'distance_m' => round($this->distanceM, 1),
            'matched' => $this->matched ? 1 : 0,
        ];
    }
}
