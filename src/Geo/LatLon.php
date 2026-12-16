<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

/**
 * A WGS84 position in decimal degrees. Internal geometries are always list<LatLon>.
 */
final class LatLon
{
    public function __construct(public readonly float $lat, public readonly float $lon)
    {
        if (!is_finite($lat) || !is_finite($lon)) {
            throw new InvalidArgumentException('Coordinates must be finite numbers.');
        }
    }

    public function equals(self $other): bool
    {
        return $this->lat === $other->lat && $this->lon === $other->lon;
    }
}
