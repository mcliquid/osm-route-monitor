<?php

declare(strict_types=1);

namespace App\Planning;

/**
 * A stretch where the routed candidate leaves the GPX track. Positions are metres along the GPX.
 */
final class GpxDivergence
{
    public function __construct(
        public readonly float $fromM,
        public readonly float $toM,
        public readonly float $maxDistanceM,
    ) {
    }

    public function lengthM(): float
    {
        return $this->toM - $this->fromM;
    }

    public function midM(): float
    {
        return ($this->fromM + $this->toM) / 2;
    }

    /** @return array{from_m:float,to_m:float,length_m:float,max_distance_m:float} */
    public function toArray(): array
    {
        return [
            'from_m' => round($this->fromM, 1),
            'to_m' => round($this->toM, 1),
            'length_m' => round($this->lengthM(), 1),
            'max_distance_m' => round($this->maxDistanceM, 1),
        ];
    }
}
