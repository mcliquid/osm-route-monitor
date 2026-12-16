<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\Projection;
use App\Geo\SegmentIndex;
use App\Geo\Track;

/**
 * Finds the stretches of a GPX track that a routed candidate does not follow (SPECIFICATION section 5.3).
 *
 * Simplification compared to the section 6 comparison (which arrives with the RouteComparator in step 7):
 * the distance of each GPX sample to the route is the plain nearest distance, not progress-aware. That is enough
 * to find real detours and wrong-way routing for the planner; it can miss a GPX that doubles back along a
 * route that does not (such sections are marked unsafe for waypoints anyway).
 *
 * Hysteresis: a divergence starts where the distance exceeds gpx_enter_threshold_m, extends in both directions
 * until the distance falls below exit_threshold_m, and is kept if it is at least gpx_min_stretch_m long.
 */
final class GpxDivergenceDetector
{
    private const BRUTE_FORCE_SAMPLES = 40;

    /**
     * @param Track $gpx the resampled GPX track (sample spacing about compare.resample_step_m)
     * @return list<GpxDivergence> ordered by position
     */
    public static function detect(Track $gpx, Track $route, PlannerConfig $c): array
    {
        if ($route->count() < 2 || $gpx->count() < 2) {
            return [];
        }

        $projection = Projection::forPoints($route->points);
        $index = new SegmentIndex($projection->toXyAll($route->points), 50.0);
        $samples = $projection->toXyAll($gpx->points);
        $cumulative = $gpx->cumulative();
        $count = count($samples);

        /** @var list<float> $distance */
        $distance = [];
        foreach ($samples as $sample) {
            $nearest = INF;
            foreach ($index->within($sample, $c->searchRadiusM) as $hit) {
                $nearest = min($nearest, $hit->distance);
            }
            $distance[] = $nearest;
        }

        $result = [];
        $i = 0;
        while ($i < $count) {
            if ($distance[$i] <= $c->gpxEnterThresholdM) {
                $i++;
                continue;
            }
            $first = $i;
            while ($first > 0 && $distance[$first - 1] > $c->exitThresholdM) {
                $first--;
            }
            $last = $i;
            while ($last + 1 < $count && $distance[$last + 1] > $c->exitThresholdM) {
                $last++;
            }
            $i = $last + 1;

            $from = $cumulative[$first];
            $to = $cumulative[$last];
            if ($to - $from < $c->gpxMinStretchM) {
                continue;
            }

            $max = 0.0;
            $far = [];
            for ($k = $first; $k <= $last; $k++) {
                if (is_finite($distance[$k])) {
                    $max = max($max, $distance[$k]);
                } else {
                    $far[] = $k;
                }
            }
            $stride = max(1, intdiv(count($far), self::BRUTE_FORCE_SAMPLES));
            for ($k = 0, $n = count($far); $k < $n; $k += $stride) {
                $hit = $index->nearestBruteForce($samples[$far[$k]]);
                if ($hit !== null) {
                    $max = max($max, $hit->distance);
                }
            }
            $result[] = new GpxDivergence($from, $to, $max);
        }

        return $result;
    }
}
