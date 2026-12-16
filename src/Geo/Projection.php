<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Local equirectangular projection (SPECIFICATION section 6.1): x = R * dLambda * cos(phi0), y = R * dPhi.
 * Accurate to well below 1 % for extents under 500 km, which is plenty for distances of 10-100 m.
 */
final class Projection
{
    private readonly float $cosPhi0;

    public function __construct(public readonly LatLon $origin)
    {
        $this->cosPhi0 = max(1e-6, cos(deg2rad($origin->lat)));
    }

    /** @param list<LatLon> $points */
    public static function forPoints(array $points): self
    {
        return new self(BoundingBox::fromPoints($points)->center());
    }

    public static function forBox(BoundingBox $box): self
    {
        return new self($box->center());
    }

    public function toXy(LatLon $p): Xy
    {
        return new Xy(
            Haversine::EARTH_RADIUS_M * deg2rad($p->lon - $this->origin->lon) * $this->cosPhi0,
            Haversine::EARTH_RADIUS_M * deg2rad($p->lat - $this->origin->lat),
        );
    }

    public function toLatLon(Xy $p): LatLon
    {
        return new LatLon(
            $this->origin->lat + rad2deg($p->y / Haversine::EARTH_RADIUS_M),
            $this->origin->lon + rad2deg($p->x / (Haversine::EARTH_RADIUS_M * $this->cosPhi0)),
        );
    }

    /**
     * @param list<LatLon> $points
     * @return list<Xy>
     */
    public function toXyAll(array $points): array
    {
        $out = [];
        foreach ($points as $point) {
            $out[] = $this->toXy($point);
        }

        return $out;
    }
}
