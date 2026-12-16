<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * A segment found by SegmentIndex: the foot of the query point lies at parameter t on segment $segment
 * (from point $segment to $segment + 1), $along metres from the start of the indexed line
 * (measured in the projected plane).
 */
final class SegmentHit
{
    public function __construct(
        public readonly int $segment,
        public readonly float $t,
        public readonly float $distance,
        public readonly float $along,
    ) {
    }
}
