<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * A run of consecutive samples that lie away from the other line (SPECIFICATION section 6.5).
 */
final class Stretch
{
    public function __construct(
        /** index of the first and last sample (inclusive) */
        public readonly int $first,
        public readonly int $last,
        public readonly float $fromM,
        public readonly float $toM,
        public readonly float $maxDistanceM,
    ) {
    }

    public function lengthM(): float
    {
        return $this->toM - $this->fromM;
    }
}
