<?php

declare(strict_types=1);

namespace App\Compare;

use App\Geo\BoundingBox;
use App\Geo\Polyline;
use App\Geo\Projection;

/**
 * Geometry comparison of the current routing against the reference (SPECIFICATION section 6).
 *
 * Interpretations (documented in SPECIFICATION section 6.5):
 * - Pairing: a reference stretch is mapped onto the current line via the matched samples around it and vice
 *   versa; pairs are united if their reference intervals overlap or their gap is < merge_gap. Without the
 *   gap rule two detours 40 m apart would stay separate, because the hysteresis ends each stretch about 20 m
 *   before the junction (T-CMP-06).
 * - A group without any reference stretch (spur loop on the current route) gets the zero-length reference
 *   interval at the matched reference position before it.
 * - Across legs, groups are united under the same rule (gap < merge_gap); this covers "deviations that end and
 *   begin at the same leg boundary" (section 6.5 item 4).
 */
final class RouteComparator
{
    private const CONTEXT_M = 100.0;
    private const WAYPOINT_WINDOW_M = 50.0;

    /** @return list<Deviation> classified deviations, ordered by reference position */
    public static function compare(RouteLine $reference, RouteLine $current, CompareConfig $c): array
    {
        $projection = Projection::forPoints($reference->points);
        $ref = SampledLine::from($reference->track(), $projection, $c->resampleStepM);
        $cur = SampledLine::from($current->track(), $projection, $c->resampleStepM);

        $anchors = self::anchors($reference, $current, $ref->length(), $cur->length());
        $dRef = array_fill(0, $ref->count, 0.0);
        $dCur = array_fill(0, $cur->count, 0.0);
        /** @var array<int,float> $uRef matched position on the current line, only for matched reference samples */
        $uRef = [];
        /** @var array<int,float> $uCur */
        $uCur = [];

        /** @var list<array{refFrom:float,refTo:float,curFrom:float,curTo:float,hasRef:bool,leg:int}> $groups */
        $groups = [];
        $legs = count($anchors) - 1;
        for ($leg = 0; $leg < $legs; $leg++) {
            [$ra, $ca] = $anchors[$leg];
            [$rb, $cb] = $anchors[$leg + 1];
            $isLast = $leg === $legs - 1;
            [$ri0, $ri1] = $ref->sampleRange($ra, $rb, !$isLast);
            [$ci0, $ci1] = $cur->sampleRange($ca, $cb, !$isLast);

            self::match($ref, $ri0, $ri1, $cur, $ca, $cb, $c, $dRef, $uRef);
            self::match($cur, $ci0, $ci1, $ref, $ra, $rb, $c, $dCur, $uCur);

            $pairs = [];
            foreach (self::stretches($ref, $ri0, $ri1, $dRef, $c) as $s) {
                [$before, $after] = self::anchorsAround($uRef, $ri0, $ri1, $s->first, $s->last, $ca, $cb);
                $pairs[] = ['refFrom' => $s->fromM, 'refTo' => $s->toM, 'curFrom' => min($before, $after), 'curTo' => max($before, $after), 'hasRef' => true, 'leg' => $leg];
            }
            foreach (self::stretches($cur, $ci0, $ci1, $dCur, $c) as $s) {
                [$before, $after] = self::anchorsAround($uCur, $ci0, $ci1, $s->first, $s->last, $ra, $rb);
                $pairs[] = ['refFrom' => min($before, $after), 'refTo' => max($before, $after), 'curFrom' => $s->fromM, 'curTo' => $s->toM, 'hasRef' => false, 'leg' => $leg];
            }
            foreach (self::unite($pairs, $c->mergeGapM) as $group) {
                $groups[] = $group;
            }
        }
        $groups = self::unite($groups, $c->mergeGapM);

        $deviations = [];
        foreach ($groups as $g) {
            $deviations[] = self::deviation('detour', $reference, $current, $ref, $cur, $dRef, $dCur, $g['refFrom'], $g['refTo'], $g['curFrom'], $g['curTo'], $c);
        }
        foreach (WaypointShiftDetector::detect($reference, $current, $c) as $shift) {
            $deviations[] = self::waypointDeviation($shift, $reference, $current, $c);
        }

        $classified = array_map(static fn (Deviation $d): Deviation => DeviationClassifier::classify($d, $c), $deviations);
        usort($classified, static fn (Deviation $a, Deviation $b): int => $a->refFromM <=> $b->refFromM ?: strcmp($a->kind, $b->kind));

        $lengthGap = $current->length() - $reference->length();
        $relativeThreshold = max(200.0, $reference->length() * 0.15);
        $largeLengthGap = abs($lengthGap) > $relativeThreshold;
        $smallExtra = $lengthGap > max($c->minStretchM, 55.0) && $lengthGap <= 200.0;
        if ($classified === [] && ($largeLengthGap || $smallExtra)) {
            $classified[] = DeviationClassifier::classify(
                self::deviation('detour', $reference, $current, $ref, $cur, $dRef, $dCur, 0.0, $ref->length(), 0.0, $cur->length(), $c),
                $c,
            );
        }

        return $classified;
    }

    /**
     * Leg boundaries: start, end and every waypoint matched on both lines, with non-decreasing positions.
     *
     * @return list<array{0:float,1:float}> [reference position, current position]
     */
    private static function anchors(RouteLine $reference, RouteLine $current, float $refLength, float $curLength): array
    {
        $anchors = [[0.0, 0.0]];
        $count = min(count($reference->snaps), count($current->snaps));
        for ($k = 1; $k < $count - 1; $k++) {
            $r = $reference->snaps[$k];
            $u = $current->snaps[$k];
            [$lastR, $lastC] = $anchors[count($anchors) - 1];
            if ($r->matched && $u->matched && $r->refPosM >= $lastR && $u->refPosM >= $lastC
                && $r->refPosM <= $refLength && $u->refPosM <= $curLength) {
                $anchors[] = [$r->refPosM, $u->refPosM];
            }
        }
        $anchors[] = [$refLength, $curLength];

        return $anchors;
    }

    /**
     * Section 6.4: progress-aware distance of the samples i0..i1 of $a to the leg [bFrom, bTo] of $b.
     *
     * Among the candidates within match_radius the earliest one along $b wins. "Candidate" is read as a run of
     * consecutive segments of $b near the sample (one branch); its nearest point gives d and u. Taking the
     * earliest single segment instead would measure to the end vertex of the previous segment.
     *
     * @param list<float> $d distances, written for i0..i1
     * @param array<int,float> $u matched positions, written for matched samples
     * @param-out list<float> $d
     */
    private static function match(SampledLine $a, int $i0, int $i1, SampledLine $b, float $bFrom, float $bTo, CompareConfig $c, array &$d, array &$u): void
    {
        if ($i0 > $i1) {
            return;
        }
        [$s0, $s1] = $b->segmentRange($bFrom, $bTo);
        $uLast = $bFrom;
        for ($i = $i0; $i <= $i1; $i++) {
            $x = $a->xs[$i];
            $y = $a->ys[$i];
            $bestD = INF;
            $bestU = 0.0;
            $minD = INF;
            $inGroup = false;
            $groupDone = false;
            $previous = -2;
            foreach ($b->hits($x, $y, $c->searchRadiusM, $s0, $s1) as [$segment, $hu, $hd]) {
                $hu = $hu < $bFrom ? $bFrom : ($hu > $bTo ? $bTo : $hu);
                if ($hu < $uLast - $c->backtrackToleranceM) {
                    continue;
                }
                if ($hd < $minD) {
                    $minD = $hd;
                }
                if ($groupDone) {
                    continue;
                }
                if ($hd <= $c->matchRadiusM) {
                    if ($inGroup && $segment !== $previous + 1) {
                        $groupDone = true;
                        continue;
                    }
                    $inGroup = true;
                    $previous = $segment;
                    if ($hd < $bestD) {
                        $bestD = $hd;
                        $bestU = $hu;
                    }
                } elseif ($inGroup) {
                    $groupDone = true;
                }
            }
            if ($inGroup) {
                $d[$i] = $bestD;
                $u[$i] = $bestU;
                $uLast = $bestU;
            } else {
                [$hu, $hd] = $b->nearest($x, $y, $s0, $s1);
                $hu = $hu < $bFrom ? $bFrom : ($hu > $bTo ? $bTo : $hu);
                $d[$i] = $hd;
                if ($hu >= $uLast - $c->backtrackToleranceM) {
                    $u[$i] = $hu;
                    $uLast = $hu;
                }
            }
        }
    }

    /**
     * @param list<float> $d
     * @return list<Stretch> with global sample indices
     */
    private static function stretches(SampledLine $line, int $i0, int $i1, array $d, CompareConfig $c): array
    {
        if ($i0 > $i1) {
            return [];
        }
        $length = $i1 - $i0 + 1;
        $found = Stretches::find(
            array_slice($line->pos, $i0, $length),
            array_slice($d, $i0, $length),
            $c->enterThresholdM,
            $c->exitThresholdM,
            $c->mergeGapM,
            $c->minStretchM,
        );

        return array_map(
            static fn (Stretch $s): Stretch => new Stretch($s->first + $i0, $s->last + $i0, $s->fromM, $s->toM, $s->maxDistanceM),
            $found,
        );
    }

    /**
     * Matched positions on the other line just before and just after a stretch (leg ends if there are none).
     *
     * @param array<int,float> $u
     * @return array{0:float,1:float}
     */
    private static function anchorsAround(array $u, int $i0, int $i1, int $first, int $last, float $legFrom, float $legTo): array
    {
        $before = $legFrom;
        for ($i = $first - 1; $i >= $i0; $i--) {
            if (isset($u[$i])) {
                $before = $u[$i];
                break;
            }
        }
        $after = $legTo;
        for ($i = $last + 1; $i <= $i1; $i++) {
            if (isset($u[$i])) {
                $after = $u[$i];
                break;
            }
        }

        return [$before, $after];
    }

    /**
     * Unites pairs whose reference intervals overlap or are less than $gap apart. A group that contains no
     * reference stretch collapses to a zero-length reference interval at its start.
     *
     * @param list<array{refFrom:float,refTo:float,curFrom:float,curTo:float,hasRef:bool,leg:int}> $pairs
     * @return list<array{refFrom:float,refTo:float,curFrom:float,curTo:float,hasRef:bool,leg:int}>
     */
    private static function unite(array $pairs, float $gap): array
    {
        usort($pairs, static fn (array $a, array $b): int => $a['refFrom'] <=> $b['refFrom'] ?: $a['curFrom'] <=> $b['curFrom']);
        $groups = [];
        foreach ($pairs as $pair) {
            $n = count($groups);
            if ($n > 0 && $pair['refFrom'] - $groups[$n - 1]['refTo'] < $gap) {
                $g = $groups[$n - 1];
                $groups[$n - 1] = [
                    'refFrom' => min($g['refFrom'], $pair['refFrom']),
                    'refTo' => max($g['refTo'], $pair['refTo']),
                    'curFrom' => min($g['curFrom'], $pair['curFrom']),
                    'curTo' => max($g['curTo'], $pair['curTo']),
                    'hasRef' => $g['hasRef'] || $pair['hasRef'],
                    'leg' => $g['leg'],
                ];
            } else {
                $groups[] = $pair;
            }
        }

        return array_map(
            static fn (array $g): array => $g['hasRef'] ? $g : ['refTo' => $g['refFrom']] + $g,
            $groups,
        );
    }

    /**
     * @param list<float> $dRef
     * @param list<float> $dCur
     */
    private static function deviation(
        string $kind,
        RouteLine $reference,
        RouteLine $current,
        SampledLine $ref,
        SampledLine $cur,
        array $dRef,
        array $dCur,
        float $refFrom,
        float $refTo,
        float $curFrom,
        float $curTo,
        CompareConfig $c,
    ): Deviation {
        $max = 0.0;
        [$i0, $i1] = $ref->sampleRange($refFrom, $refTo);
        for ($i = $i0; $i <= $i1; $i++) {
            $max = max($max, $dRef[$i]);
        }
        [$j0, $j1] = $cur->sampleRange($curFrom, $curTo);
        for ($j = $j0; $j <= $j1; $j++) {
            $max = max($max, $dCur[$j]);
        }

        return self::build($kind, $reference, $current, $refFrom, $refTo, $curFrom, $curTo, $max, $c);
    }

    private static function waypointDeviation(WaypointShift $shift, RouteLine $reference, RouteLine $current, CompareConfig $c): Deviation
    {
        $refLength = $reference->length();
        $curLength = $current->length();

        return self::build(
            'waypoint_shift',
            $reference,
            $current,
            max(0.0, $shift->refPosM - self::WAYPOINT_WINDOW_M),
            min($refLength, $shift->refPosM + self::WAYPOINT_WINDOW_M),
            max(0.0, $shift->curPosM - self::WAYPOINT_WINDOW_M),
            min($curLength, $shift->curPosM + self::WAYPOINT_WINDOW_M),
            $shift->distanceM,
            $c,
            $shift->waypointIndex,
            $shift->unmatched,
        );
    }

    private static function build(
        string $kind,
        RouteLine $reference,
        RouteLine $current,
        float $refFrom,
        float $refTo,
        float $curFrom,
        float $curTo,
        float $maxDistance,
        CompareConfig $c,
        ?int $waypointIndex = null,
        bool $unmatched = false,
    ): Deviation {
        $refPart = $reference->track()->slice($refFrom - self::CONTEXT_M, $refTo + self::CONTEXT_M);
        $curPart = $current->track()->slice($curFrom - self::CONTEXT_M, $curTo + self::CONTEXT_M);

        return new Deviation(
            $kind,
            $refFrom,
            $refTo,
            $curFrom,
            $curTo,
            $maxDistance,
            Polyline::encode($refPart),
            Polyline::encode($curPart),
            BoundingBox::fromPoints([...$refPart, ...$curPart])->buffered($c->bboxBufferM),
            WayTags::dominant($reference->waySegments, $refFrom, $refTo),
            WayTags::dominant($current->waySegments, $curFrom, $curTo),
            self::tagValues($reference, $refFrom, $refTo),
            self::tagValues($current, $curFrom, $curTo),
            $waypointIndex,
            $unmatched,
        );
    }

    /** @return array<string,list<string>> */
    private static function tagValues(RouteLine $line, float $from, float $to): array
    {
        return [
            'highway' => WayTags::valuesByLength($line->waySegments, $from, $to, 'highway'),
            'surface' => WayTags::valuesByLength($line->waySegments, $from, $to, 'surface'),
        ];
    }
}
