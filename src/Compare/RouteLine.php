<?php

declare(strict_types=1);

namespace App\Compare;

use App\Geo\LatLon;
use App\Geo\Track;
use App\Planning\AssembledRoute;
use App\Planning\WaypointSnap;
use App\Routing\WaySegment;
use InvalidArgumentException;

/**
 * One side of a comparison: the routed line, its way segments and where each waypoint lies on it.
 */
final class RouteLine
{
    private ?Track $track = null;

    /**
     * @param list<LatLon> $points
     * @param list<WaySegment> $waySegments positions in metres along $points (Haversine)
     * @param list<WaypointSnap> $snaps one per waypoint, ordered by waypoint index
     */
    public function __construct(
        public readonly array $points,
        public readonly array $waySegments,
        public readonly array $snaps,
    ) {
        if (count($points) < 2) {
            throw new InvalidArgumentException('A route line needs at least two points.');
        }
        if (count($snaps) < 2) {
            throw new InvalidArgumentException('A route line needs at least the start and end waypoint.');
        }
    }

    public static function fromAssembled(AssembledRoute $route): self
    {
        return new self($route->geometry, $route->waySegments, $route->snaps);
    }

    public function track(): Track
    {
        return $this->track ??= new Track($this->points);
    }

    public function length(): float
    {
        return $this->track()->length();
    }
}
