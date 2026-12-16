<?php

declare(strict_types=1);

namespace App\Compare;

use App\Geo\Projection;
use App\Geo\Resampler;
use App\Geo\Track;

/**
 * A line resampled to a fixed step (SPECIFICATION section 6.1) in flat arrays, with a uniform segment grid
 * (cell 50 m, section 6.4). Flat float arrays instead of objects keep 2 x 31 000 samples (312 km) fast and small.
 *
 * Sample i lies at position i * step along the original line (the last one at its full length), so positions are
 * on the same Haversine axis as waypoint snaps, way segments and chunk spans.
 */
final class SampledLine
{
    private const CELL_M = 50.0;
    private const KEY_OFFSET = 1 << 20;
    private const KEY_STRIDE = 1 << 21;

    public readonly int $count;

    /** @var array<int,list<int>> */
    private array $cells = [];

    /**
     * @param list<float> $xs
     * @param list<float> $ys
     * @param list<float> $pos
     */
    private function __construct(public readonly array $xs, public readonly array $ys, public readonly array $pos, public readonly float $step)
    {
        $this->count = count($xs);
        for ($i = 0; $i < $this->count - 1; $i++) {
            $x0 = (int) floor(min($xs[$i], $xs[$i + 1]) / self::CELL_M);
            $x1 = (int) floor(max($xs[$i], $xs[$i + 1]) / self::CELL_M);
            $y0 = (int) floor(min($ys[$i], $ys[$i + 1]) / self::CELL_M);
            $y1 = (int) floor(max($ys[$i], $ys[$i + 1]) / self::CELL_M);
            for ($cx = $x0; $cx <= $x1; $cx++) {
                for ($cy = $y0; $cy <= $y1; $cy++) {
                    $this->cells[($cx + self::KEY_OFFSET) * self::KEY_STRIDE + $cy + self::KEY_OFFSET][] = $i;
                }
            }
        }
    }

    public static function from(Track $track, Projection $projection, float $step): self
    {
        $points = Resampler::resample($track->points, $step);
        if (count($points) < 2) {
            $points = [$track->points[0], $track->points[0]];
        }
        $length = $track->length();
        $xs = [];
        $ys = [];
        $pos = [];
        $last = count($points) - 1;
        foreach ($points as $i => $point) {
            $xy = $projection->toXy($point);
            $xs[] = $xy->x;
            $ys[] = $xy->y;
            $pos[] = $i === $last ? $length : min($length, $i * $step);
        }

        return new self($xs, $ys, $pos, $step);
    }

    public function length(): float
    {
        return $this->pos[$this->count - 1];
    }

    /**
     * Indices of the samples with a position in [from, to] ($toExclusive: [from, to)).
     *
     * @return array{0:int,1:int} first > last if there is none
     */
    public function sampleRange(float $from, float $to, bool $toExclusive = false): array
    {
        $last = $this->count - 1;
        $inside = static fn (float $p): bool => $toExclusive ? $p < $to - 1e-9 : $p <= $to + 1e-9;

        $first = max(0, min($last, (int) floor($from / $this->step)));
        while ($first > 0 && $this->pos[$first - 1] >= $from - 1e-9) {
            $first--;
        }
        while ($first <= $last && $this->pos[$first] < $from - 1e-9) {
            $first++;
        }
        $end = max(0, min($last, (int) floor($to / $this->step)));
        while ($end < $last && $inside($this->pos[$end + 1])) {
            $end++;
        }
        while ($end >= 0 && !$inside($this->pos[$end])) {
            $end--;
        }

        return [$first, $end];
    }

    /** @return array{0:int,1:int} indices of the segments that cover the positions [from, to] */
    public function segmentRange(float $from, float $to): array
    {
        $max = $this->count - 2;

        return [
            max(0, min($max, (int) floor($from / $this->step))),
            max(0, min($max, (int) floor($to / $this->step))),
        ];
    }

    /**
     * Segments in [s0, s1] within $radius of (x, y), ordered by segment index.
     *
     * @return list<array{0:int,1:float,2:float}> [segment, position of the foot point, distance]
     */
    public function hits(float $x, float $y, float $radius, int $s0, int $s1): array
    {
        $cx0 = (int) floor(($x - $radius) / self::CELL_M);
        $cx1 = (int) floor(($x + $radius) / self::CELL_M);
        $cy0 = (int) floor(($y - $radius) / self::CELL_M);
        $cy1 = (int) floor(($y + $radius) / self::CELL_M);
        $found = [];
        for ($cx = $cx0; $cx <= $cx1; $cx++) {
            $base = ($cx + self::KEY_OFFSET) * self::KEY_STRIDE + self::KEY_OFFSET;
            for ($cy = $cy0; $cy <= $cy1; $cy++) {
                foreach ($this->cells[$base + $cy] ?? [] as $segment) {
                    if ($segment < $s0 || $segment > $s1 || isset($found[$segment])) {
                        continue;
                    }
                    $hit = $this->project($segment, $x, $y);
                    $found[$segment] = $hit[1] <= $radius ? $hit : null;
                }
            }
        }
        ksort($found);
        $hits = [];
        foreach ($found as $segment => $hit) {
            if ($hit !== null) {
                $hits[] = [$segment, $hit[0], $hit[1]];
            }
        }

        return $hits;
    }

    /**
     * Exact nearest point of the segments [s0, s1].
     *
     * @return array{0:float,1:float} [position, distance]
     */
    public function nearest(float $x, float $y, int $s0, int $s1): array
    {
        $best = [$this->pos[$s0], INF];
        for ($s = $s0; $s <= $s1; $s++) {
            $hit = $this->project($s, $x, $y);
            if ($hit[1] < $best[1]) {
                $best = $hit;
            }
        }

        return $best;
    }

    /** @return array{0:float,1:float} [position, distance] */
    private function project(int $s, float $x, float $y): array
    {
        $ax = $this->xs[$s];
        $ay = $this->ys[$s];
        $dx = $this->xs[$s + 1] - $ax;
        $dy = $this->ys[$s + 1] - $ay;
        $len2 = $dx * $dx + $dy * $dy;
        $t = $len2 <= 0.0 ? 0.0 : (($x - $ax) * $dx + ($y - $ay) * $dy) / $len2;
        $t = $t < 0.0 ? 0.0 : ($t > 1.0 ? 1.0 : $t);

        return [
            $this->pos[$s] + $t * ($this->pos[$s + 1] - $this->pos[$s]),
            hypot($x - $ax - $t * $dx, $y - $ay - $t * $dy),
        ];
    }
}
