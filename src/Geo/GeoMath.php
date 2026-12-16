<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Planar helpers on projected points (metres).
 */
final class GeoMath
{
    public static function pointSegment(Xy $p, Xy $a, Xy $b): SegmentProjection
    {
        $dx = $b->x - $a->x;
        $dy = $b->y - $a->y;
        $lengthSquared = $dx * $dx + $dy * $dy;
        $t = $lengthSquared <= 0.0 ? 0.0 : (($p->x - $a->x) * $dx + ($p->y - $a->y) * $dy) / $lengthSquared;
        $t = max(0.0, min(1.0, $t));
        $fx = $a->x + $t * $dx;
        $fy = $a->y + $t * $dy;

        return new SegmentProjection(hypot($p->x - $fx, $p->y - $fy), $t, new Xy($fx, $fy));
    }

    public static function distance(Xy $a, Xy $b): float
    {
        return hypot($b->x - $a->x, $b->y - $a->y);
    }

    /**
     * Absolute change of direction in degrees (0-180) when travelling a -> b -> c.
     * Degenerate (zero-length) legs count as no turn.
     */
    public static function turnAngleDeg(Xy $a, Xy $b, Xy $c): float
    {
        $v1x = $b->x - $a->x;
        $v1y = $b->y - $a->y;
        $v2x = $c->x - $b->x;
        $v2y = $c->y - $b->y;
        if (hypot($v1x, $v1y) < 1e-9 || hypot($v2x, $v2y) < 1e-9) {
            return 0.0;
        }
        $angle = abs(atan2($v1x * $v2y - $v1y * $v2x, $v1x * $v2x + $v1y * $v2y));

        return rad2deg($angle);
    }
}
