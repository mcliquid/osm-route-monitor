<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Track clean-up (SPECIFICATION section 5.1 steps 1 and 2): drop consecutive duplicates and isolated GPS spikes.
 */
final class TrackCleaner
{
    public const DUPLICATE_M = 0.5;
    public const SPIKE_LEG_M = 200.0;
    public const SPIKE_CLOSE_M = 50.0;

    /**
     * @param list<LatLon> $points
     * @return array{points: list<LatLon>, removed_duplicates: int, removed_outliers: int}
     */
    public static function clean(array $points): array
    {
        $deduped = [];
        $duplicates = 0;
        foreach ($points as $point) {
            if ($deduped !== [] && Haversine::distance($deduped[count($deduped) - 1], $point) < self::DUPLICATE_M) {
                $duplicates++;
                continue;
            }
            $deduped[] = $point;
        }

        $kept = [];
        $outliers = 0;
        $count = count($deduped);
        for ($i = 0; $i < $count; $i++) {
            if ($i > 0 && $i < $count - 1 && $kept !== []) {
                $previous = $kept[count($kept) - 1];
                $next = $deduped[$i + 1];
                if (
                    Haversine::distance($previous, $deduped[$i]) > self::SPIKE_LEG_M
                    && Haversine::distance($deduped[$i], $next) > self::SPIKE_LEG_M
                    && Haversine::distance($previous, $next) < self::SPIKE_CLOSE_M
                ) {
                    $outliers++;
                    continue;
                }
            }
            $kept[] = $deduped[$i];
        }

        return ['points' => $kept, 'removed_duplicates' => $duplicates, 'removed_outliers' => $outliers];
    }
}
