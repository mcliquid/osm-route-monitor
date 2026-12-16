<?php

declare(strict_types=1);

namespace App\Gpx;

use App\Geo\BoundingBox;
use App\Geo\LatLon;

/**
 * A validated, cleaned upload ready to be stored (SPECIFICATION sections 4.1 and 4.2).
 */
final class GpxImport
{
    /**
     * @param list<LatLon> $points cleaned track (duplicates and spikes removed)
     * @param list<LatLon> $simplified Douglas-Peucker 2 m, stored as routes.gpx_geometry
     * @param list<string> $warnings German, shown to the user (no errors)
     */
    public function __construct(
        public readonly string $sha256,
        public readonly array $points,
        public readonly array $simplified,
        public readonly float $lengthM,
        public readonly bool $isLoop,
        public readonly BoundingBox $bbox,
        public readonly array $warnings,
        public readonly int $rawPointCount,
        public readonly int $removedOutliers,
    ) {
    }
}
