<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\GeoMath;
use App\Geo\LatLon;
use App\Geo\Projection;
use App\Geo\Resampler;
use App\Geo\Track;
use App\Geo\TrackCleaner;

/**
 * Automatic waypoint selection and refinement (SPECIFICATION sections 5.1 - 5.3). Pure functions, no I/O.
 */
final class WaypointPlanner
{
    private const SEARCH_STEP_M = 10.0;
    private const GRID_STRIDE = 2000003;

    /**
     * Section 5.1: remove duplicates and GPS spikes, then resample to compare.resample_step_m.
     *
     * @param list<LatLon> $points
     */
    public static function prepare(array $points, PlannerConfig $c): Track
    {
        $cleaned = TrackCleaner::clean($points)['points'];

        return new Track(Resampler::resample($cleaned, $c->resampleStepM));
    }

    /**
     * Section 5.2. The first and last point are always fixed; the points in between are placed about
     * waypoint_spacing_m apart at the nearest "safe" position.
     *
     * @param Track $gpx the prepared (cleaned, resampled) track
     */
    public static function plan(Track $gpx, PlannerConfig $c): WaypointPlan
    {
        $length = $gpx->length();
        $first = new Waypoint($gpx->points[0], 0.0, null, true);
        $last = new Waypoint($gpx->points[$gpx->count() - 1], $length, null, true);
        if ($length < 1.0) {
            return new WaypointPlan([$first, $last]);
        }

        $zones = self::unsafeZones($gpx, $c);
        $n = max(1, (int) ceil($length / $c->waypointSpacingM));

        /** @var list<Waypoint> $inner */
        $inner = [];
        for ($k = 1; $k < $n; $k++) {
            $target = $k * $length / $n;
            [$position, $risky] = self::nearestSafe($target, $zones, $target - $c->searchWindowM, $target + $c->searchWindowM, $length);
            $inner[] = new Waypoint($gpx->pointAt($position), $position, null, false, $risky);
        }

        // Step 5: drop points that are too close to their predecessor; start and end always stay.
        /** @var list<Waypoint> $kept */
        $kept = [];
        $previous = 0.0;
        foreach ($inner as $waypoint) {
            if ($waypoint->gpxPosM - $previous >= $c->minSpacingM) {
                $kept[] = $waypoint;
                $previous = $waypoint->gpxPosM;
            }
        }
        while ($kept !== [] && $length - $kept[array_key_last($kept)]->gpxPosM < $c->minSpacingM) {
            array_pop($kept);
        }

        return new WaypointPlan([$first, ...$kept, $last]);
    }

    /**
     * Section 5.3: GPX divergences of a routed candidate.
     *
     * @return list<GpxDivergence>
     */
    public static function divergences(Track $gpx, Track $reference, PlannerConfig $c): array
    {
        return GpxDivergenceDetector::detect($gpx, $reference, $c);
    }

    /**
     * Section 5.3 refinement: one new waypoint at the safe GPX position nearest to the middle of each divergence
     * that contains no waypoint yet (longest divergences first, at most max_inserted_per_iteration, never closer
     * than refine_min_spacing_m to a neighbour).
     *
     * @return WaypointPlan|null null if there is nothing to insert (call markSuspicious() for the rest)
     */
    public static function refine(Track $gpx, Track $reference, WaypointPlan $plan, PlannerConfig $c): ?WaypointPlan
    {
        $divergences = self::divergences($gpx, $reference, $c);
        if ($divergences === []) {
            return null;
        }
        usort($divergences, static fn (GpxDivergence $a, GpxDivergence $b): int => $b->lengthM() <=> $a->lengthM() ?: $a->fromM <=> $b->fromM);

        $zones = self::unsafeZones($gpx, $c);
        $length = $gpx->length();
        $positions = array_map(static fn (Waypoint $w): float => $w->gpxPosM, $plan->waypoints);

        /** @var list<Waypoint> $inserted */
        $inserted = [];
        foreach ($divergences as $divergence) {
            if (count($inserted) >= $c->maxInsertedPerIteration) {
                break;
            }
            if (self::containsWaypoint($plan, $divergence)) {
                continue;
            }
            [$position, $risky] = self::nearestSafe($divergence->midM(), $zones, $divergence->fromM, $divergence->toM, $length);
            $tooClose = false;
            foreach ($positions as $existing) {
                if (abs($existing - $position) < $c->refineMinSpacingM) {
                    $tooClose = true;
                    break;
                }
            }
            if ($tooClose) {
                continue;
            }
            $inserted[] = new Waypoint($gpx->pointAt($position), $position, null, false, $risky);
            $positions[] = $position;
        }
        if ($inserted === []) {
            return null;
        }

        $all = [...$plan->waypoints, ...$inserted];
        usort($all, static fn (Waypoint $a, Waypoint $b): int => $a->gpxPosM <=> $b->gpxPosM);

        return new WaypointPlan($all);
    }

    /**
     * Section 5.3: waypoints inside a divergence are flagged ("possibly on the wrong way"); all others are cleared.
     *
     * @param list<GpxDivergence> $divergences
     */
    public static function markSuspicious(WaypointPlan $plan, array $divergences): WaypointPlan
    {
        $waypoints = [];
        foreach ($plan->waypoints as $waypoint) {
            $inside = false;
            foreach ($divergences as $divergence) {
                if ($waypoint->gpxPosM >= $divergence->fromM && $waypoint->gpxPosM <= $divergence->toM) {
                    $inside = true;
                    break;
                }
            }
            $waypoints[] = $waypoint->withSuspicious($inside);
        }

        return new WaypointPlan($waypoints);
    }

    /**
     * Section 5.2 step 1: intervals of GPX positions where a waypoint would be unreliable.
     *
     * - self proximity: another part of the track (more than self_proximity_min_along_m away along the track)
     *   passes within self_proximity_m (crossings, out-and-back, parallel guidance, start/end of loops);
     * - direction change: the course change over +/- turn_window_m exceeds turn_max_deg.
     * Every flagged stretch is widened by unsafe_buffer_m on both sides; overlapping intervals are merged.
     *
     * @return list<array{0:float,1:float}> sorted, non-overlapping [from, to] intervals
     */
    public static function unsafeZones(Track $gpx, PlannerConfig $c): array
    {
        $count = $gpx->count();
        if ($count < 2) {
            return [];
        }
        $cumulative = $gpx->cumulative();
        $length = $gpx->length();
        $projection = Projection::forPoints($gpx->points);
        $xy = $projection->toXyAll($gpx->points);

        $flagged = array_fill(0, $count, false);

        // Self proximity via a grid (cell size 50 m, never smaller than the radius).
        $cell = max(50.0, $c->selfProximityM);
        /** @var array<int,list<int>> $grid */
        $grid = [];
        $cellOf = static fn (float $v): int => (int) floor($v / $cell);
        foreach ($xy as $i => $p) {
            $grid[$cellOf($p->x) * self::GRID_STRIDE + $cellOf($p->y)][] = $i;
        }
        foreach ($xy as $i => $p) {
            $cx = $cellOf($p->x);
            $cy = $cellOf($p->y);
            for ($dx = -1; $dx <= 1 && !$flagged[$i]; $dx++) {
                for ($dy = -1; $dy <= 1 && !$flagged[$i]; $dy++) {
                    foreach ($grid[($cx + $dx) * self::GRID_STRIDE + ($cy + $dy)] ?? [] as $j) {
                        if (
                            abs($cumulative[$i] - $cumulative[$j]) > $c->selfProximityMinAlongM
                            && GeoMath::distance($p, $xy[$j]) < $c->selfProximityM
                        ) {
                            $flagged[$i] = true;
                            break;
                        }
                    }
                }
            }
        }

        // Direction change over a window of +/- turn_window_m.
        $window = $c->turnWindowM;
        for ($i = 0; $i < $count; $i++) {
            if ($flagged[$i] || $cumulative[$i] - $window < 0.0 || $cumulative[$i] + $window > $length) {
                continue;
            }
            $before = $projection->toXy($gpx->pointAt($cumulative[$i] - $window));
            $after = $projection->toXy($gpx->pointAt($cumulative[$i] + $window));
            if (GeoMath::turnAngleDeg($before, $xy[$i], $after) > $c->turnMaxDeg) {
                $flagged[$i] = true;
            }
        }

        $zones = [];
        $i = 0;
        while ($i < $count) {
            if (!$flagged[$i]) {
                $i++;
                continue;
            }
            $start = $i;
            while ($i + 1 < $count && $flagged[$i + 1]) {
                $i++;
            }
            $from = $cumulative[$start] - $c->unsafeBufferM;
            $to = $cumulative[$i] + $c->unsafeBufferM;
            $i++;
            if ($zones !== [] && $from <= $zones[array_key_last($zones)][1]) {
                $zones[array_key_last($zones)][1] = max($zones[array_key_last($zones)][1], $to);
            } else {
                $zones[] = [$from, $to];
            }
        }

        return $zones;
    }

    /**
     * The safe position closest to $target within [$min, $max] (clipped to the track), searched in 10 m steps; on a
     * tie the smaller position wins. Without a safe position the target itself is used and flagged as risky.
     *
     * @param list<array{0:float,1:float}> $zones
     * @return array{0:float,1:bool} position and risky flag
     */
    private static function nearestSafe(float $target, array $zones, float $min, float $max, float $length): array
    {
        $target = max(0.0, min($length, $target));
        $min = max(0.0, $min);
        $max = min($length, $max);

        for ($offset = 0.0; $offset <= max($target - $min, $max - $target); $offset += self::SEARCH_STEP_M) {
            foreach ([$target - $offset, $target + $offset] as $candidate) {
                if ($candidate >= $min && $candidate <= $max && !self::inZone($candidate, $zones)) {
                    return [$candidate, false];
                }
            }
        }

        return [$target, true];
    }

    /** @param list<array{0:float,1:float}> $zones */
    private static function inZone(float $position, array $zones): bool
    {
        $lo = 0;
        $hi = count($zones) - 1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($position < $zones[$mid][0]) {
                $hi = $mid - 1;
            } elseif ($position > $zones[$mid][1]) {
                $lo = $mid + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    private static function containsWaypoint(WaypointPlan $plan, GpxDivergence $divergence): bool
    {
        foreach ($plan->waypoints as $waypoint) {
            if ($waypoint->gpxPosM >= $divergence->fromM && $waypoint->gpxPosM <= $divergence->toM) {
                return true;
            }
        }

        return false;
    }
}
