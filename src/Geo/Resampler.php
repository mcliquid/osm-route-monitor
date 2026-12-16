<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

/**
 * Resamples a line to a fixed step along its Haversine length (SPECIFICATION section 5.1 step 4).
 *
 * Points are interpolated linearly in lat/lon, which is identical to linear interpolation in the local
 * equirectangular projection (an affine map), and keeps positions consistent with Haversine lengths.
 * The first and the last original point are always kept.
 */
final class Resampler
{
    /**
     * @param list<LatLon> $points
     * @return list<LatLon>
     */
    public static function resample(array $points, float $stepM): array
    {
        if ($stepM <= 0.0) {
            throw new InvalidArgumentException('Step must be positive.');
        }
        $count = count($points);
        if ($count < 2) {
            return $points;
        }

        $track = new Track($points);
        $length = $track->length();
        if ($length <= 0.0) {
            return [$points[0], $points[$count - 1]];
        }

        $cumulative = $track->cumulative();
        $out = [$points[0]];
        $segment = 0;
        for ($position = $stepM; $position < $length - 0.01; $position += $stepM) {
            while ($segment < $count - 2 && $cumulative[$segment + 1] < $position) {
                $segment++;
            }
            $span = $cumulative[$segment + 1] - $cumulative[$segment];
            $f = $span <= 0.0 ? 0.0 : ($position - $cumulative[$segment]) / $span;
            $out[] = Track::interpolate($points[$segment], $points[$segment + 1], max(0.0, min(1.0, $f)));
        }
        $out[] = $points[$count - 1];

        return $out;
    }
}
