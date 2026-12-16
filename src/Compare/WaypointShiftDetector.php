<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * Section 6.3: a waypoint shifted if the current routing passes it clearly farther away than the reference
 * (snap_cur - snap_ref > compare.waypoint_shift_m), or if it was not found at all.
 */
final class WaypointShiftDetector
{
    /** @return list<WaypointShift> */
    public static function detect(RouteLine $reference, RouteLine $current, CompareConfig $c): array
    {
        $shifts = [];
        $count = min(count($reference->snaps), count($current->snaps));
        for ($k = 0; $k < $count; $k++) {
            $ref = $reference->snaps[$k];
            $cur = $current->snaps[$k];
            $unmatched = $ref->matched && !$cur->matched;
            if ($unmatched || $cur->distanceM - $ref->distanceM > $c->waypointShiftM) {
                $shifts[] = new WaypointShift($k, $ref->refPosM, $cur->refPosM, $cur->distanceM, $unmatched);
            }
        }

        return $shifts;
    }
}
