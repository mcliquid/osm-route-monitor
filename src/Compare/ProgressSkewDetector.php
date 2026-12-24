<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * Finds extra distance on the current line where samples stay near the reference but arc-length
 * along the current line grows faster than along the matched reference interval (ordered route).
 */
final class ProgressSkewDetector
{
    /**
     * @param array<int,float> $dCur
     * @param array<int,float> $uCur
     */
    public static function hasSurplus(SampledLine $cur, array $dCur, array $uCur, CompareConfig $c): bool
    {
        foreach (self::surplusGroups($cur, $dCur, $uCur, $c, 0) as $_) {
            return true;
        }

        return false;
    }

    /**
     * @param array<int,float> $dCur
     * @param array<int,float> $uCur reference position for matched current samples
     * @return list<array{refFrom:float,refTo:float,curFrom:float,curTo:float,hasRef:bool,leg:int}>
     */
    public static function surplusGroups(SampledLine $cur, array $dCur, array $uCur, CompareConfig $c, int $leg): array
    {
        $pairs = [];
        $n = $cur->count;
        $i = 0;
        while ($i < $n) {
            while ($i < $n && !self::tracked($i, $dCur, $uCur, $c)) {
                $i++;
            }
            if ($i >= $n) {
                break;
            }
            $start = $i;
            while ($i < $n && self::tracked($i, $dCur, $uCur, $c)) {
                $i++;
            }
            $end = $i - 1;
            $pair = self::pair($cur, $dCur, $uCur, $start, $end, $c, $leg);
            if ($pair !== null) {
                $pairs[] = $pair;
            }
        }

        return $pairs;
    }

    /**
     * @param array<int,float> $dCur
     * @param array<int,float> $uCur
     */
    private static function tracked(int $i, array $dCur, array $uCur, CompareConfig $c): bool
    {
        return isset($uCur[$i]);
    }

    /**
     * @param array<int,float> $dCur
     * @param array<int,float> $uCur
     * @return array{refFrom:float,refTo:float,curFrom:float,curTo:float,hasRef:bool,leg:int}|null
     */
    private static function pair(SampledLine $cur, array $dCur, array $uCur, int $i0, int $i1, CompareConfig $c, int $leg): ?array
    {
        if (!isset($uCur[$i0], $uCur[$i1])) {
            return null;
        }
        $refFrom = $uCur[$i0];
        $refTo = $uCur[$i1];
        $curFrom = $cur->pos[$i0];
        $curTo = $cur->pos[$i1];
        $curAdvance = max(0.0, $curTo - $curFrom);
        $refAdvance = max(0.0, $refTo - $refFrom);
        $surplus = $curAdvance - $refAdvance;
        $minSurplus = max($c->minStretchM, 55.0);
        if ($surplus <= $minSurplus) {
            return null;
        }
        if ($refAdvance < 5.0) {
            return [
                'refFrom' => $refFrom,
                'refTo' => $refFrom,
                'curFrom' => $curFrom,
                'curTo' => $curTo,
                'hasRef' => false,
                'leg' => $leg,
            ];
        }
        $maxD = 0.0;
        for ($i = $i0; $i <= $i1; $i++) {
            $maxD = max($maxD, $dCur[$i] ?? INF);
        }
        if ($maxD > $c->enterThresholdM) {
            return null;
        }

        return [
            'refFrom' => $refFrom,
            'refTo' => max($refFrom, $refTo),
            'curFrom' => $curFrom,
            'curTo' => $curTo,
            'hasRef' => true,
            'leg' => $leg,
        ];
    }
}