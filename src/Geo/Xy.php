<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * A point in a local metric plane (metres), see Projection.
 */
final class Xy
{
    public function __construct(public readonly float $x, public readonly float $y)
    {
    }
}
