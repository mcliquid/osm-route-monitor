<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Result of projecting a point onto a segment: distance in metres, parameter t in [0, 1] and the foot point.
 */
final class SegmentProjection
{
    public function __construct(
        public readonly float $distance,
        public readonly float $t,
        public readonly Xy $foot,
    ) {
    }
}
