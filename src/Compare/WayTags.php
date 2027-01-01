<?php

declare(strict_types=1);

namespace App\Compare;

use App\Routing\WaySegment;

/**
 * Way-tag statistics over a position range of a route (SPECIFICATION section 6.5 item 5, 6.6).
 */
final class WayTags
{
    /** A zero-length range (pure spur on the other side) looks at this window around the point. */
    private const POINT_WINDOW_M = 10.0;

    /**
     * Dominant way-tag strings in [from, to], weighted by length, at most $max entries.
     *
     * @param list<WaySegment> $segments
     * @return list<string>
     */
    public static function dominant(array $segments, float $from, float $to, int $max = 3): array
    {
        $out = [];
        foreach (array_keys(self::valuesByLength($segments, $from, $to, 'highway')) as $highway) {
            foreach (self::overlaps($segments, $from, $to) as [$segment]) {
                if (self::value($segment->waytags, 'highway') === $highway) {
                    $out[] = $segment->waytags;
                    break;
                }
            }
            if (count($out) >= $max) {
                break;
            }
        }
        if ($out !== []) {
            return $out;
        }
        $weights = [];
        foreach (self::overlaps($segments, $from, $to) as [$segment, $length]) {
            $weights[$segment->waytags] = ($weights[$segment->waytags] ?? 0.0) + $length;
        }
        arsort($weights);

        return array_slice(array_map('strval', array_keys($weights)), 0, $max);
    }

    /**
     * Values of $key on [from, to] ordered by covered length (longest first).
     *
     * @param list<WaySegment> $segments
     * @return list<string>
     */
    public static function valuesByLength(array $segments, float $from, float $to, string $key): array
    {
        $weights = self::valuesByLengthMap($segments, $from, $to, $key);
        arsort($weights);

        return array_map('strval', array_keys($weights));
    }

    /**
     * @param list<WaySegment> $segments
     * @return array<string,float> value => metres on range
     */
    public static function valuesByLengthMap(array $segments, float $from, float $to, string $key): array
    {
        $weights = [];
        foreach (self::overlaps($segments, $from, $to) as [$segment, $length]) {
            $value = self::value($segment->waytags, $key);
            if ($value === null) {
                continue;
            }
            $weights[$value] = ($weights[$value] ?? 0.0) + $length;
        }

        return $weights;
    }

    /**
     * All values of $key that occur on [from, to].
     *
     * @param list<WaySegment> $segments
     * @return list<string>
     */
    public static function values(array $segments, float $from, float $to, string $key): array
    {
        $values = [];
        foreach (self::overlaps($segments, $from, $to) as [$segment]) {
            $value = self::value($segment->waytags, $key);
            if ($value !== null) {
                $values[$value] = true;
            }
        }

        return array_map('strval', array_keys($values));
    }

    /** Value of $key in a BRouter waytags string ("highway=secondary surface=asphalt"). */
    public static function value(string $waytags, string $key): ?string
    {
        foreach (preg_split('/\s+/', trim($waytags)) ?: [] as $pair) {
            $eq = strpos($pair, '=');
            if ($eq !== false && substr($pair, 0, $eq) === $key) {
                return substr($pair, $eq + 1);
            }
        }

        return null;
    }

    /**
     * @param list<WaySegment> $segments
     * @return list<array{0:WaySegment,1:float}> segment and overlap length
     */
    private static function overlaps(array $segments, float $from, float $to): array
    {
        if ($to - $from < 1e-6) {
            $from -= self::POINT_WINDOW_M;
            $to += self::POINT_WINDOW_M;
        }
        $out = [];
        foreach ($segments as $segment) {
            $overlap = min($to, $segment->toM) - max($from, $segment->fromM);
            if ($overlap > 0.0) {
                $out[] = [$segment, $overlap];
            }
        }

        return $out;
    }
}
