<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\LatLon;
use App\Geo\Projection;
use App\Geo\Track;

/**
 * Validates a BRouter answer against the requested via points (SCOPE_RESET section 4.4).
 */
final class RoutingGeometryValidator
{
    public const MAX_SNAP_DISTANCE_M = 200.0;

    /**
     * @param list<LatLon> $requested
     */
    public static function assertWaypointsOnRoute(array $requested, RoutingResult $result): void
    {
        if ($requested === []) {
            return;
        }
        if (count($result->geometry) < 2) {
            throw new RoutingException('The response has fewer than two coordinates.', ErrorClass::INVALID_RESPONSE);
        }
        foreach ($result->geometry as $vertex) {
            if (!is_finite($vertex->lat) || !is_finite($vertex->lon) || abs($vertex->lat) > 90 || abs($vertex->lon) > 180) {
                throw new RoutingException('The response contains invalid coordinates.', ErrorClass::INVALID_RESPONSE);
            }
        }

        $track = new Track($result->geometry);
        $proj = Projection::forPoints(array_merge($requested, $result->geometry));
        $notBefore = 0.0;
        foreach ($requested as $i => $point) {
            $hit = self::nearestOnTrack($track, $proj, $point, $notBefore);
            if ($hit === null) {
                throw new RoutingException('No route segment near via point ' . ($i + 1) . '.', ErrorClass::INVALID_RESPONSE);
            }
            if ($hit['along'] < $notBefore - 1.0) {
                throw new RoutingException(
                    'Via points are not in order along the route (point ' . ($i + 1) . ').',
                    ErrorClass::INVALID_RESPONSE,
                );
            }
            if ($hit['distance'] > self::MAX_SNAP_DISTANCE_M) {
                throw new RoutingException(sprintf(
                    'Via point %d is %.0f m from the route (maximum %.0f m).',
                    $i + 1,
                    $hit['distance'],
                    self::MAX_SNAP_DISTANCE_M,
                ), ErrorClass::INVALID_RESPONSE);
            }
            $notBefore = $hit['along'];
        }
    }

    /**
     * @return array{along:float,distance:float}|null
     */
    private static function nearestOnTrack(Track $track, Projection $proj, LatLon $point, float $minAlong): ?array
    {
        $xy = $proj->toXy($point);
        $best = null;
        $points = $track->points;
        $count = count($points);
        for ($seg = 0; $seg < $count - 1; $seg++) {
            $a = $proj->toXy($points[$seg]);
            $b = $proj->toXy($points[$seg + 1]);
            $hit = self::nearestOnSegment($xy, $a, $b);
            $along = $track->positionOnSegment($seg, $hit['t']);
            if ($along < $minAlong - 1.0) {
                continue;
            }
            if ($best === null || $hit['distance'] < $best['distance']) {
                $best = ['along' => $along, 'distance' => $hit['distance']];
            }
        }

        return $best;
    }

    /**
     * @return array{t:float,distance:float}
     */
    private static function nearestOnSegment(\App\Geo\Xy $p, \App\Geo\Xy $a, \App\Geo\Xy $b): array
    {
        $dx = $b->x - $a->x;
        $dy = $b->y - $a->y;
        $len2 = $dx * $dx + $dy * $dy;
        if ($len2 < 1e-12) {
            $dist = hypot($p->x - $a->x, $p->y - $a->y);

            return ['t' => 0.0, 'distance' => $dist];
        }
        $t = max(0.0, min(1.0, (($p->x - $a->x) * $dx + ($p->y - $a->y) * $dy) / $len2));
        $qx = $a->x + $t * $dx;
        $qy = $a->y + $t * $dy;
        $dist = hypot($p->x - $qx, $p->y - $qy);

        return ['t' => $t, 'distance' => $dist];
    }
}