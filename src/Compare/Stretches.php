<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * Hysteresis, merging and minimum length of deviation stretches (SPECIFICATION section 6.5 steps 1 and 2).
 *
 * Boundary behaviour (T-CMP-16), all comparisons strict:
 * - a stretch starts at a sample with d > enter (d = enter does not start one);
 * - from there it extends to both sides over all samples with d > exit (d = exit ends it);
 *   extending backwards is the symmetric reading of "Fortsetzung, solange d > exit": a detour is recognised
 *   from the point where the line leaves, not only from where it is already 25 m away;
 * - stretches whose gap is < merge_gap are merged (gap = merge_gap stays separate);
 * - stretches shorter than min_stretch are dropped (length = min_stretch stays), unless max d > 3 x enter.
 * The length of a stretch is the distance between the positions of its first and last sample.
 */
final class Stretches
{
    /**
     * @param list<float> $positions sample positions, ascending
     * @param list<float> $distances distance of each sample to the other line
     * @return list<Stretch>
     */
    public static function find(array $positions, array $distances, float $enter, float $exit, float $mergeGap, float $minStretch): array
    {
        $count = count($positions);
        /** @var list<Stretch> $raw */
        $raw = [];
        $i = 0;
        while ($i < $count) {
            if (!($distances[$i] > $enter)) {
                $i++;
                continue;
            }
            $first = $i;
            while ($first > 0 && $distances[$first - 1] > $exit) {
                $first--;
            }
            if ($raw !== [] && $first <= $raw[count($raw) - 1]->last) {
                $first = $raw[count($raw) - 1]->last + 1;
            }
            $last = $i;
            while ($last + 1 < $count && $distances[$last + 1] > $exit) {
                $last++;
            }
            $raw[] = self::stretch($positions, $distances, $first, $last);
            $i = $last + 1;
        }

        /** @var list<Stretch> $merged */
        $merged = [];
        foreach ($raw as $stretch) {
            $previous = $merged === [] ? null : $merged[count($merged) - 1];
            if ($previous !== null && $stretch->fromM - $previous->toM < $mergeGap) {
                $merged[count($merged) - 1] = self::stretch($positions, $distances, $previous->first, $stretch->last);
            } else {
                $merged[] = $stretch;
            }
        }

        return array_values(array_filter(
            $merged,
            static fn (Stretch $s): bool => !($s->lengthM() < $minStretch) || $s->maxDistanceM > 3 * $enter,
        ));
    }

    /**
     * @param list<float> $positions
     * @param list<float> $distances
     */
    private static function stretch(array $positions, array $distances, int $first, int $last): Stretch
    {
        $max = 0.0;
        for ($k = $first; $k <= $last; $k++) {
            $max = max($max, $distances[$k]);
        }

        return new Stretch($first, $last, $positions[$first], $positions[$last], $max);
    }
}
