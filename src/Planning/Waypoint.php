<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\LatLon;

/**
 * One waypoint ("Stützpunkt") of a route. Immutable; the with*() methods return modified copies.
 */
final class Waypoint
{
    public function __construct(
        public readonly LatLon $point,
        /** position along the (resampled) GPX track in metres */
        public readonly float $gpxPosM,
        /** position along the routed reference once the waypoint was projected onto it */
        public readonly ?float $refPosM = null,
        /** start and end point: may be moved but not deleted */
        public readonly bool $locked = false,
        /** no safe position was found near the target (UI shows a warning symbol) */
        public readonly bool $risky = false,
        /** lies inside a GPX divergence: "waypoint possibly on the wrong way" (UI shows it in red) */
        public readonly bool $suspicious = false,
    ) {
    }

    public function withPoint(LatLon $point, ?float $refPosM): self
    {
        return new self($point, $this->gpxPosM, $refPosM, $this->locked, $this->risky, $this->suspicious);
    }

    public function withSuspicious(bool $suspicious): self
    {
        return new self($this->point, $this->gpxPosM, $this->refPosM, $this->locked, $this->risky, $suspicious);
    }

    /** @return array{lat:float,lon:float,gpx_pos_m:float,ref_pos_m:?float,locked:int,risky:int,suspicious:int} */
    public function toArray(): array
    {
        return [
            'lat' => round($this->point->lat, 6),
            'lon' => round($this->point->lon, 6),
            'gpx_pos_m' => round($this->gpxPosM, 1),
            'ref_pos_m' => $this->refPosM === null ? null : round($this->refPosM, 1),
            'locked' => $this->locked ? 1 : 0,
            'risky' => $this->risky ? 1 : 0,
            'suspicious' => $this->suspicious ? 1 : 0,
        ];
    }

    /** @param array<array-key,mixed> $row */
    public static function fromArray(array $row): self
    {
        $ref = $row['ref_pos_m'] ?? null;

        return new self(
            new LatLon((float) ($row['lat'] ?? 0), (float) ($row['lon'] ?? 0)),
            (float) ($row['gpx_pos_m'] ?? 0),
            is_numeric($ref) ? (float) $ref : null,
            !empty($row['locked']),
            !empty($row['risky']),
            !empty($row['suspicious']),
        );
    }
}
