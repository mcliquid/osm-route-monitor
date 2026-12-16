<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Douglas-Peucker line simplification (iterative, so 200 000 points cannot exhaust the call stack).
 */
final class Simplifier
{
    /**
     * @param list<LatLon> $points
     * @return list<LatLon> subset of $points including the first and last point
     */
    public static function douglasPeucker(array $points, float $toleranceM): array
    {
        $count = count($points);
        if ($count < 3) {
            return $points;
        }

        $xy = Projection::forPoints($points)->toXyAll($points);
        $keep = array_fill(0, $count, false);
        $keep[0] = true;
        $keep[$count - 1] = true;

        $stack = [[0, $count - 1]];
        while ($stack !== []) {
            [$first, $last] = array_pop($stack);
            $maxDistance = -1.0;
            $maxIndex = -1;
            for ($i = $first + 1; $i < $last; $i++) {
                $distance = GeoMath::pointSegment($xy[$i], $xy[$first], $xy[$last])->distance;
                if ($distance > $maxDistance) {
                    $maxDistance = $distance;
                    $maxIndex = $i;
                }
            }
            if ($maxIndex !== -1 && $maxDistance > $toleranceM) {
                $keep[$maxIndex] = true;
                $stack[] = [$first, $maxIndex];
                $stack[] = [$maxIndex, $last];
            }
        }

        $out = [];
        foreach ($points as $i => $point) {
            if ($keep[$i]) {
                $out[] = $point;
            }
        }

        return $out;
    }
}
