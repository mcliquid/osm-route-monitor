<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

/**
 * Uniform grid over the segments of one projected polyline (cell size 50 m by default).
 * Answers "which segments are within r metres of p" without scanning the whole line.
 */
final class SegmentIndex
{
    private const KEY_OFFSET = 1 << 20;
    private const KEY_STRIDE = 1 << 21;

    /** @var list<float> cumulative planar length per point */
    private array $cumulative = [];

    /** @var array<int,list<int>> cell key => segment indices */
    private array $cells = [];

    /**
     * @param list<Xy> $points at least one point; a single point has no segments
     */
    public function __construct(private readonly array $points, private readonly float $cellSize = 50.0)
    {
        if ($points === []) {
            throw new InvalidArgumentException('SegmentIndex needs at least one point.');
        }
        if ($cellSize <= 0.0) {
            throw new InvalidArgumentException('Cell size must be positive.');
        }

        $sum = 0.0;
        $count = count($points);
        for ($i = 0; $i < $count; $i++) {
            if ($i > 0) {
                $sum += GeoMath::distance($points[$i - 1], $points[$i]);
            }
            $this->cumulative[] = $sum;
        }
        for ($i = 0; $i < $count - 1; $i++) {
            $a = $points[$i];
            $b = $points[$i + 1];
            $x0 = $this->cell(min($a->x, $b->x));
            $x1 = $this->cell(max($a->x, $b->x));
            $y0 = $this->cell(min($a->y, $b->y));
            $y1 = $this->cell(max($a->y, $b->y));
            for ($cx = $x0; $cx <= $x1; $cx++) {
                for ($cy = $y0; $cy <= $y1; $cy++) {
                    $this->cells[self::key($cx, $cy)][] = $i;
                }
            }
        }
    }

    public function segmentCount(): int
    {
        return count($this->points) - 1;
    }

    public function totalLength(): float
    {
        return $this->cumulative[count($this->cumulative) - 1];
    }

    /**
     * All segments whose distance to $p is at most $radius, ordered by segment index.
     *
     * @return list<SegmentHit>
     */
    public function within(Xy $p, float $radius): array
    {
        $seen = [];
        $hits = [];
        $x0 = $this->cell($p->x - $radius);
        $x1 = $this->cell($p->x + $radius);
        $y0 = $this->cell($p->y - $radius);
        $y1 = $this->cell($p->y + $radius);
        for ($cx = $x0; $cx <= $x1; $cx++) {
            for ($cy = $y0; $cy <= $y1; $cy++) {
                foreach ($this->cells[self::key($cx, $cy)] ?? [] as $segment) {
                    if (isset($seen[$segment])) {
                        continue;
                    }
                    $seen[$segment] = true;
                    $hit = $this->hit($segment, $p);
                    if ($hit->distance <= $radius) {
                        $hits[] = $hit;
                    }
                }
            }
        }
        usort($hits, static fn (SegmentHit $a, SegmentHit $b): int => $a->segment <=> $b->segment);

        return $hits;
    }

    /** Exact nearest segment by scanning all segments (fallback when nothing is within the grid radius). */
    public function nearestBruteForce(Xy $p): ?SegmentHit
    {
        $best = null;
        for ($i = 0, $n = $this->segmentCount(); $i < $n; $i++) {
            $hit = $this->hit($i, $p);
            if ($best === null || $hit->distance < $best->distance) {
                $best = $hit;
            }
        }

        return $best;
    }

    /** Distance of $p to a given segment. */
    public function hit(int $segment, Xy $p): SegmentHit
    {
        $a = $this->points[$segment];
        $b = $this->points[$segment + 1];
        $projection = GeoMath::pointSegment($p, $a, $b);
        $along = $this->cumulative[$segment] + $projection->t * ($this->cumulative[$segment + 1] - $this->cumulative[$segment]);

        return new SegmentHit($segment, $projection->t, $projection->distance, $along);
    }

    private function cell(float $coordinate): int
    {
        return (int) floor($coordinate / $this->cellSize);
    }

    private static function key(int $cx, int $cy): int
    {
        return ($cx + self::KEY_OFFSET) * self::KEY_STRIDE + ($cy + self::KEY_OFFSET);
    }
}
