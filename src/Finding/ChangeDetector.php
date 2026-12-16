<?php

declare(strict_types=1);

namespace App\Finding;

use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\Resampler;
use App\Repository\DeviationRecord;

/**
 * "Wesentlich verändert" (SPECIFICATION section 7.2): compares a new deviation with the last notified (or first) one.
 */
final class ChangeDetector
{
    private const RESAMPLE_M = 20.0;

    public function __construct(private readonly FindingConfig $config)
    {
    }

    public function isSignificant(DeviationRecord $new, DeviationRecord $base): bool
    {
        $deltaChange = abs($new->deltaLengthM - $base->deltaLengthM);
        if ($deltaChange > max($this->config->changeDeltaM, $this->config->changeDeltaRatio * abs($base->deltaLengthM))) {
            return true;
        }
        if ($base->severity === 'minor' && $new->severity === 'major') {
            return true;
        }
        if ($base->kind === 'geometry_shift' && $new->kind === 'detour') {
            return true;
        }

        return $this->hausdorff($new->curPart, $base->curPart) > $this->config->changeGeometryM;
    }

    /** Discrete symmetric Hausdorff distance in metres of two encoded polylines resampled to 20 m; 0 if one is empty. */
    public function hausdorff(string $encodedA, string $encodedB): float
    {
        if ($encodedA === '' || $encodedB === '') {
            return 0.0;
        }
        $a = Polyline::decode($encodedA);
        $b = Polyline::decode($encodedB);
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $a = count($a) > 1 ? Resampler::resample($a, self::RESAMPLE_M) : $a;
        $b = count($b) > 1 ? Resampler::resample($b, self::RESAMPLE_M) : $b;
        $projection = Projection::forPoints([...$a, ...$b]);
        $xa = $projection->toXyAll($a);
        $xb = $projection->toXyAll($b);

        return max(self::directed($xa, $xb), self::directed($xb, $xa));
    }

    /**
     * @param list<\App\Geo\Xy> $from
     * @param list<\App\Geo\Xy> $to
     */
    private static function directed(array $from, array $to): float
    {
        $max = 0.0;
        foreach ($from as $p) {
            $min = INF;
            foreach ($to as $q) {
                $d = ($p->x - $q->x) ** 2 + ($p->y - $q->y) ** 2;
                if ($d < $min) {
                    $min = $d;
                    if ($min <= $max) {
                        break;
                    }
                }
            }
            $max = max($max, $min);
        }

        return sqrt($max);
    }
}
