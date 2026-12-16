<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Great-circle distances on a sphere with the mean earth radius (SPECIFICATION section 5.1).
 */
final class Haversine
{
    public const EARTH_RADIUS_M = 6371008.8;

    public static function distance(LatLon $a, LatLon $b): float
    {
        $phi1 = deg2rad($a->lat);
        $phi2 = deg2rad($b->lat);
        $dPhi = $phi2 - $phi1;
        $dLambda = deg2rad($b->lon - $a->lon);

        $h = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }

    /**
     * Cumulative distance for every point; the first entry is always 0.0.
     *
     * @param list<LatLon> $points
     * @return list<float>
     */
    public static function cumulative(array $points): array
    {
        $cumulative = [];
        $sum = 0.0;
        $previous = null;
        foreach ($points as $point) {
            if ($previous !== null) {
                $sum += self::distance($previous, $point);
            }
            $cumulative[] = $sum;
            $previous = $point;
        }

        return $cumulative;
    }

    /** @param list<LatLon> $points */
    public static function length(array $points): float
    {
        $cumulative = self::cumulative($points);

        return $cumulative === [] ? 0.0 : $cumulative[count($cumulative) - 1];
    }
}
