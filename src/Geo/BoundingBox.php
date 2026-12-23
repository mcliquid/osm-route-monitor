<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

final class BoundingBox
{
    public function __construct(
        public readonly float $minLat,
        public readonly float $minLon,
        public readonly float $maxLat,
        public readonly float $maxLon,
    ) {
        if ($minLat > $maxLat || $minLon > $maxLon) {
            throw new InvalidArgumentException('Invalid bounding box.');
        }
    }

    /** @param list<LatLon> $points */
    public static function fromPoints(array $points): self
    {
        if ($points === []) {
            throw new InvalidArgumentException('Cannot build a bounding box from no points.');
        }
        $minLat = $maxLat = $points[0]->lat;
        $minLon = $maxLon = $points[0]->lon;
        foreach ($points as $point) {
            $minLat = min($minLat, $point->lat);
            $maxLat = max($maxLat, $point->lat);
            $minLon = min($minLon, $point->lon);
            $maxLon = max($maxLon, $point->lon);
        }

        return new self($minLat, $minLon, $maxLat, $maxLon);
    }

    /** Storage format of routes.bbox: JSON [minLon, minLat, maxLon, maxLat]. */
    public function toJson(): string
    {
        return json_encode([$this->minLon, $this->minLat, $this->maxLon, $this->maxLat], JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($data) || count($data) !== 4 || !array_is_list($data)) {
            throw new InvalidArgumentException('Invalid bounding box JSON.');
        }
        [$minLon, $minLat, $maxLon, $maxLat] = $data;
        if (!is_numeric($minLon) || !is_numeric($minLat) || !is_numeric($maxLon) || !is_numeric($maxLat)) {
            throw new InvalidArgumentException('Invalid bounding box JSON.');
        }

        return new self((float) $minLat, (float) $minLon, (float) $maxLat, (float) $maxLon);
    }

    public function center(): LatLon
    {
        return new LatLon(($this->minLat + $this->maxLat) / 2, ($this->minLon + $this->maxLon) / 2);
    }

    /** Grow by a distance in metres on every side (equirectangular approximation). */
    public function buffered(float $metres): self
    {
        $dLat = rad2deg($metres / Haversine::EARTH_RADIUS_M);
        $cos = max(0.01, cos(deg2rad(max(abs($this->minLat), abs($this->maxLat)))));
        $dLon = $dLat / $cos;

        return new self(
            max(-90.0, $this->minLat - $dLat),
            max(-180.0, $this->minLon - $dLon),
            min(90.0, $this->maxLat + $dLat),
            min(180.0, $this->maxLon + $dLon),
        );
    }

    public function contains(LatLon $point): bool
    {
        return $point->lat >= $this->minLat && $point->lat <= $this->maxLat
            && $point->lon >= $this->minLon && $point->lon <= $this->maxLon;
    }

    public function union(self $other): self
    {
        return new self(
            min($this->minLat, $other->minLat),
            min($this->minLon, $other->minLon),
            max($this->maxLat, $other->maxLat),
            max($this->maxLon, $other->maxLon),
        );
    }
}
