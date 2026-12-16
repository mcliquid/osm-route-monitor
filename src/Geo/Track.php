<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

/**
 * A polyline with cumulative Haversine positions ("position s" in SPECIFICATION section 1).
 * Immutable; all positions are metres from the first point.
 */
final class Track
{
    /** @var list<float> */
    private readonly array $cumulative;

    /** @param list<LatLon> $points at least one point */
    public function __construct(public readonly array $points)
    {
        if ($points === []) {
            throw new InvalidArgumentException('A track needs at least one point.');
        }
        $this->cumulative = Haversine::cumulative($points);
    }

    public function count(): int
    {
        return count($this->points);
    }

    public function length(): float
    {
        return $this->cumulative[count($this->cumulative) - 1];
    }

    /** @return list<float> */
    public function cumulative(): array
    {
        return $this->cumulative;
    }

    public function positionOfPoint(int $index): float
    {
        return $this->cumulative[$index];
    }

    /** Position of the foot point at parameter $t on segment $segment. */
    public function positionOnSegment(int $segment, float $t): float
    {
        return $this->cumulative[$segment] + $t * ($this->cumulative[$segment + 1] - $this->cumulative[$segment]);
    }

    /** Index i of the segment (point i to i + 1) that contains position $s; clamped to the track. */
    public function segmentAt(float $s): int
    {
        $n = count($this->points);
        if ($n < 2) {
            return 0;
        }
        $lo = 0;
        $hi = $n - 2;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->cumulative[$mid] <= $s) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }

    /** Interpolated point at position $s (clamped to [0, length]). */
    public function pointAt(float $s): LatLon
    {
        $n = count($this->points);
        if ($n === 1 || $s <= 0.0) {
            return $this->points[0];
        }
        if ($s >= $this->length()) {
            return $this->points[$n - 1];
        }
        $i = $this->segmentAt($s);
        $span = $this->cumulative[$i + 1] - $this->cumulative[$i];
        $f = $span <= 0.0 ? 0.0 : ($s - $this->cumulative[$i]) / $span;

        return self::interpolate($this->points[$i], $this->points[$i + 1], $f);
    }

    /**
     * Points between positions $from and $to including interpolated end points.
     *
     * @return list<LatLon>
     */
    public function slice(float $from, float $to): array
    {
        $from = max(0.0, min($from, $this->length()));
        $to = max($from, min($to, $this->length()));
        $out = [$this->pointAt($from)];
        $n = count($this->points);
        for ($i = $this->segmentAt($from) + 1; $i < $n; $i++) {
            if ($this->cumulative[$i] <= $from) {
                continue;
            }
            if ($this->cumulative[$i] >= $to) {
                break;
            }
            $out[] = $this->points[$i];
        }
        $out[] = $this->pointAt($to);

        return $out;
    }

    /** Linear interpolation in lat/lon, which equals interpolation in the local projection (affine map). */
    public static function interpolate(LatLon $a, LatLon $b, float $f): LatLon
    {
        return new LatLon($a->lat + ($b->lat - $a->lat) * $f, $a->lon + ($b->lon - $a->lon) * $f);
    }
}
