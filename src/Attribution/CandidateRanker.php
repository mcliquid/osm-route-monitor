<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\SegmentIndex;

/**
 * Scores Overpass changes against a deviation (SPECIFICATION section 11.4).
 */
final class CandidateRanker
{
    private const WEIGHTS = [
        'highway' => 1.0,
        'access' => 1.0,
        'bicycle' => 1.0,
        'vehicle' => 1.0,
        'oneway' => 1.0,
        'oneway:bicycle' => 1.0,
        'barrier' => 1.0,
        'junction' => 1.0,
        'except' => 1.0,
        'construction' => 1.0,
        'route' => 1.0,
        'motor_vehicle' => 0.8,
        'motorroad' => 0.8,
        'bicycle_road' => 0.8,
        'cyclestreet' => 0.8,
        'surface' => 0.7,
        'smoothness' => 0.7,
        'tracktype' => 0.7,
        'maxspeed' => 0.4,
        'lanes' => 0.4,
        'lit' => 0.4,
    ];

    /**
     * @param list<OsmChange>|iterable<OsmChange> $changes
     * @return list<Candidate>
     */
    public static function rank(iterable $changes, string $refPart, string $curPart, int $max): array
    {
        if ($max <= 0) {
            return [];
        }
        $context = self::context($refPart, $curPart);
        if ($context === null) {
            return [];
        }

        $candidates = [];
        foreach ($changes as $change) {
            $candidate = self::score($change, $context);
            if ($candidate === null) {
                continue;
            }
            $candidates[] = $candidate;
            if (count($candidates) > $max * 4) {
                usort($candidates, static fn (Candidate $a, Candidate $b): int => $b->score <=> $a->score ?: $a->change->id <=> $b->change->id);
                $candidates = array_slice($candidates, 0, $max * 2);
            }
        }
        usort($candidates, static fn (Candidate $a, Candidate $b): int => $b->score <=> $a->score ?: $a->change->id <=> $b->change->id);

        return array_slice($candidates, 0, $max);
    }

    /**
     * @return array{
     *   projection:Projection,
     *   refIndex:?SegmentIndex,
     *   curIndex:?SegmentIndex,
     *   inner:?SegmentIndex
     * }|null
     */
    private static function context(string $refPart, string $curPart): ?array
    {
        $ref = $refPart === '' ? [] : Polyline::decode($refPart);
        $cur = $curPart === '' ? [] : Polyline::decode($curPart);
        if ($ref === [] && $cur === []) {
            return null;
        }
        $projection = Projection::forPoints([...$ref, ...$cur]);
        $refIndex = count($ref) >= 2 ? new SegmentIndex($projection->toXyAll($ref)) : null;
        $curIndex = count($cur) >= 2 ? new SegmentIndex($projection->toXyAll($cur)) : null;
        $inner = count($ref) >= 2 ? new SegmentIndex($projection->toXyAll(self::inner($ref))) : null;

        return [
            'projection' => $projection,
            'refIndex' => $refIndex,
            'curIndex' => $curIndex,
            'inner' => $inner,
        ];
    }

    /**
     * @param array{projection:Projection,refIndex:?SegmentIndex,curIndex:?SegmentIndex,inner:?SegmentIndex} $context
     */
    private static function score(OsmChange $change, array $context): ?Candidate
    {
        if ($change->action === 'delete' && !$change->visible) {
            return null;
        }
        if ($change->action === 'delete' && $change->changeset === null) {
            return null;
        }
        $diff = self::tagDiff($change->oldTags, $change->newTags);
        $geometryChanged = self::geometryChanged($change);
        $relevance = self::relevance($change, $diff, $geometryChanged);
        if ($relevance <= 0.0 && !$geometryChanged) {
            return null;
        }
        if ($relevance <= 0.0 && $geometryChanged) {
            $relevance = 0.5;
        }
        $distance = self::distance($change, $context['projection'], $context['refIndex'], $context['curIndex']);
        if ($distance === null) {
            if ($change->type === 'relation'
                && (isset($change->newTags['type']) && $change->newTags['type'] === 'restriction'
                    || isset($change->oldTags['type']) && $change->oldTags['type'] === 'restriction')) {
                return new Candidate($change, $diff, $geometryChanged, 100.0, $relevance * 0.3, ['Einschränkung ohne Ortsbezug']);
            }

            return null;
        }
        $proximity = max(0.0, 1.0 - min($distance, 100.0) / 100.0);
        $score = $relevance * $proximity;
        $touchesInner = $context['inner'] !== null && self::touches($change, $context['projection'], $context['inner'], 25.0);
        if ($touchesInner) {
            $score = min(1.0, $score + 0.2);
        }
        if ($score <= 0.0) {
            return null;
        }

        return new Candidate(
            $change,
            $diff,
            $geometryChanged,
            $distance,
            $score,
            self::reasons($change, $diff, $geometryChanged, $touchesInner),
        );
    }

    /**
     * @param array<string,string> $old
     * @param array<string,string> $new
     * @return array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>}
     */
    public static function tagDiff(array $old, array $new): array
    {
        $added = [];
        $removed = [];
        $changed = [];
        foreach ($new as $key => $value) {
            if (!array_key_exists($key, $old)) {
                $added[$key] = $value;
            } elseif ($old[$key] !== $value) {
                $changed[$key] = [$old[$key], $value];
            }
        }
        foreach ($old as $key => $value) {
            if (!array_key_exists($key, $new)) {
                $removed[$key] = $value;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     */
    private static function relevance(OsmChange $change, array $diff, bool $geometryChanged): float
    {
        if ($change->type === 'relation'
            && (isset($change->newTags['type']) && $change->newTags['type'] === 'restriction'
                || isset($change->oldTags['type']) && $change->oldTags['type'] === 'restriction')) {
            return 1.0;
        }
        if (($change->action === 'create' || $change->action === 'delete') && (isset($change->newTags['highway']) || isset($change->oldTags['highway']))) {
            return 1.0;
        }
        $max = 0.0;
        foreach (array_keys($diff['added'] + $diff['removed'] + $diff['changed']) as $key) {
            $max = max($max, self::weight((string) $key));
        }
        if ($max <= 0.0 && $geometryChanged) {
            return 0.5;
        }

        return $max;
    }

    private static function weight(string $key): float
    {
        if (isset(self::WEIGHTS[$key])) {
            return self::WEIGHTS[$key];
        }
        if (str_starts_with($key, 'restriction') || str_starts_with($key, 'cycleway')) {
            return str_starts_with($key, 'restriction') ? 1.0 : 0.8;
        }

        return 0.1;
    }

    private static function geometryChanged(OsmChange $change): bool
    {
        if ($change->action === 'create' || $change->action === 'delete') {
            return $change->type !== 'relation' || $change->oldGeometry !== [] || $change->newGeometry !== [];
        }
        if (count($change->oldGeometry) !== count($change->newGeometry)) {
            return true;
        }
        foreach ($change->oldGeometry as $i => $point) {
            if (!isset($change->newGeometry[$i]) || !$point->equals($change->newGeometry[$i])) {
                return true;
            }
        }

        return false;
    }

    private static function distance(OsmChange $change, Projection $projection, ?SegmentIndex $refIndex, ?SegmentIndex $curIndex): ?float
    {
        $points = self::geometryPoints($change);
        if ($points === []) {
            return null;
        }
        $min = INF;
        foreach ($points as $point) {
            $xy = $projection->toXy($point);
            if ($refIndex !== null) {
                $hit = $refIndex->nearestBruteForce($xy);
                if ($hit !== null) {
                    $min = min($min, $hit->distance);
                }
            }
            if ($curIndex !== null) {
                $hit = $curIndex->nearestBruteForce($xy);
                if ($hit !== null) {
                    $min = min($min, $hit->distance);
                }
            }
        }

        return $min === INF ? null : $min;
    }

    /** @return list<LatLon> */
    private static function geometryPoints(OsmChange $change): array
    {
        if ($change->newGeometry !== []) {
            return $change->newGeometry;
        }
        if ($change->oldGeometry !== []) {
            return $change->oldGeometry;
        }

        return [];
    }

    private static function touches(OsmChange $change, Projection $projection, SegmentIndex $inner, float $radius): bool
    {
        foreach (self::geometryPoints($change) as $point) {
            if ($inner->within($projection->toXy($point), $radius) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<LatLon> $points
     * @return list<LatLon>
     */
    private static function inner(array $points): array
    {
        if (count($points) <= 4) {
            return $points;
        }

        return array_slice($points, 1, -1);
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     * @return list<string>
     */
    private static function reasons(OsmChange $change, array $diff, bool $geometryChanged, bool $onReference): array
    {
        $where = $onReference ? ' (auf Referenzabschnitt)' : '';
        $reasons = [];
        if ($change->action === 'delete' && isset($change->oldTags['highway'])) {
            $reasons[] = 'Weg gelöscht' . $where;
        }
        if ($change->action === 'create' && isset($change->newTags['highway'])) {
            $reasons[] = 'Weg angelegt' . $where;
        }
        foreach ($diff['added'] as $key => $value) {
            $reasons[] = sprintf('Tag %s=%s hinzugefügt%s', $key, $value, $where);
        }
        foreach ($diff['removed'] as $key => $value) {
            $reasons[] = sprintf('Tag %s=%s entfernt%s', $key, $value, $where);
        }
        foreach ($diff['changed'] as $key => [$before, $after]) {
            $reasons[] = sprintf('%s=%s → %s=%s%s', $key, $before, $key, $after, $where);
        }
        if ($reasons === [] && $geometryChanged) {
            $reasons[] = 'Geometrie geändert' . $where;
        }

        return $reasons;
    }
}