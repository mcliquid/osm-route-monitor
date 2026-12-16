<?php

declare(strict_types=1);

namespace App\Gpx;

use App\Geo\LatLon;

/**
 * Raw result of GpxParser: the points of all non-empty segments in document order.
 * Either all trk/trkseg segments or, if there are none, all rte routes (one segment each).
 */
final class ParsedGpx
{
    /** @param list<list<LatLon>> $segments non-empty segments */
    public function __construct(public readonly array $segments)
    {
    }

    public function pointCount(): int
    {
        $count = 0;
        foreach ($this->segments as $segment) {
            $count += count($segment);
        }

        return $count;
    }

    /** @return list<LatLon> */
    public function points(): array
    {
        $points = [];
        foreach ($this->segments as $segment) {
            foreach ($segment as $point) {
                $points[] = $point;
            }
        }

        return $points;
    }
}
