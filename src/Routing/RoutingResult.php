<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\LatLon;

final class RoutingResult
{
    /**
     * @param list<LatLon> $geometry
     * @param list<WaySegment> $waySegments
     */
    public function __construct(
        public readonly array $geometry,
        public readonly float $lengthM,
        public readonly array $waySegments,
        public readonly string $engineVersion,
        public readonly int $durationMs,
        public readonly int $responseBytes,
    ) {
    }
}
