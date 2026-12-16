<?php

declare(strict_types=1);

namespace App\Tests\Unit\Compare;

use App\Compare\RouteLine;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Track;
use App\Geo\Xy;
use App\Planning\Chunk;
use App\Planning\ReferenceBuilder;
use App\Planning\Waypoint;
use App\Planning\WaypointPlan;
use App\Routing\RoutingResult;
use App\Routing\WaySegment;
use App\Tests\Support\GeoFactory;

/**
 * Builds comparison inputs from synthetic geometries (metres around the GeoFactory origin).
 */
final class CompareFactory
{
    public const TAGS = 'highway=secondary surface=asphalt';

    /**
     * Route line through $waypoints, assembled like a single-chunk routing result.
     *
     * @param list<LatLon> $points
     * @param list<LatLon> $waypoints
     * @param list<WaySegment>|null $segments default: one segment with TAGS over the whole line
     * @param float|array<int,float> $threshold
     */
    public static function line(array $points, array $waypoints, ?array $segments = null, float|array $threshold = 35.0): RouteLine
    {
        $plan = new WaypointPlan(array_map(static fn (LatLon $p): Waypoint => new Waypoint($p, 0.0), $waypoints));
        $length = Haversine::length($points);
        $segments ??= [new WaySegment(0.0, $length, self::TAGS)];
        $result = new RoutingResult($points, $length, $segments, 'test-engine', 0, 0);
        $route = ReferenceBuilder::assemble([$result], $plan, [new Chunk(0, 0, count($waypoints) - 1, $length)], $threshold);

        return RouteLine::fromAssembled($route);
    }

    /**
     * @param list<array{0:float|int,1:float|int}> $metres
     * @return list<LatLon>
     */
    public static function path(array $metres, float $step = 10.0): array
    {
        return GeoFactory::dense($metres, $step);
    }

    /** @return list<LatLon> */
    public static function points(float ...$xs): array
    {
        return GeoFactory::fromMetres(array_map(static fn (float $x): array => [$x, 0.0], $xs));
    }

    /**
     * Smooth bump of $height metres to the left of the line between positions $from and $to.
     *
     * @param list<LatLon> $points densely sampled
     * @return list<LatLon>
     */
    public static function bump(array $points, float $from, float $to, float $height): array
    {
        $projection = GeoFactory::projection();
        $track = new Track($points);
        $cumulative = $track->cumulative();
        $out = [];
        $n = count($points);
        foreach ($points as $i => $point) {
            $s = $cumulative[$i];
            if ($s <= $from || $s >= $to || $i === 0 || $i === $n - 1) {
                $out[] = $point;
                continue;
            }
            $a = $projection->toXy($points[$i - 1]);
            $b = $projection->toXy($points[$i + 1]);
            $len = hypot($b->x - $a->x, $b->y - $a->y);
            $nx = -($b->y - $a->y) / $len;
            $ny = ($b->x - $a->x) / $len;
            $h = $height * sin(M_PI * ($s - $from) / ($to - $from));
            $p = $projection->toXy($point);
            $out[] = $projection->toLatLon(new Xy($p->x + $nx * $h, $p->y + $ny * $h));
        }

        return $out;
    }

    /**
     * @param list<LatLon> $points
     * @return list<LatLon>
     */
    public static function atPositions(array $points, float ...$positions): array
    {
        $track = new Track($points);

        return array_map(static fn (float $s): LatLon => $track->pointAt($s), $positions);
    }
}
