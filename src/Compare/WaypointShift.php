<?php

declare(strict_types=1);

namespace App\Compare;

final class WaypointShift
{
    public function __construct(
        public readonly int $waypointIndex,
        public readonly float $refPosM,
        public readonly float $curPosM,
        /** snap distance in the current routing */
        public readonly float $distanceM,
        /** no position within the snap radius was found (section 6.3 "waypoint_unmatched") */
        public readonly bool $unmatched,
    ) {
    }
}
