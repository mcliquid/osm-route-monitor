<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\LatLon;
use InvalidArgumentException;

/**
 * Greedy grouping of waypoints into routing requests (SPECIFICATION section 5.4, ADR-06).
 */
final class ChunkPlanner
{
    /**
     * A chunk starts at the last point of its predecessor and grows while the GPX length between its first and last
     * point stays within chunk.max_length_m and the point count within brouter.max_points_per_request.
     * A single leg longer than the length limit forms a chunk of its own (flagged oversized).
     *
     * @return list<Chunk>
     */
    public static function chunks(WaypointPlan $plan, ChunkConfig $c): array
    {
        if ($c->maxPoints < 2) {
            throw new InvalidArgumentException('A chunk needs room for at least two points.');
        }
        $waypoints = $plan->waypoints;
        $last = count($waypoints) - 1;

        $chunks = [];
        $start = 0;
        while ($start < $last) {
            $end = $start + 1;
            while (
                $end + 1 <= $last
                && ($end + 1 - $start + 1) <= $c->maxPoints
                && $waypoints[$end + 1]->gpxPosM - $waypoints[$start]->gpxPosM <= $c->maxLengthM
            ) {
                $end++;
            }
            $length = $waypoints[$end]->gpxPosM - $waypoints[$start]->gpxPosM;
            $chunks[] = new Chunk(count($chunks), $start, $end, $length, $end - $start === 1 && $length > $c->maxLengthM);
            $start = $end;
        }

        return $chunks;
    }

    /**
     * The points of one routing request.
     *
     * @return list<LatLon>
     */
    public static function points(Chunk $chunk, WaypointPlan $plan): array
    {
        $points = [];
        for ($i = $chunk->startIndex; $i <= $chunk->endIndex; $i++) {
            $points[] = $plan->waypoints[$i]->point;
        }

        return $points;
    }

    /**
     * Setup warnings (German, shown to the user) for chunks that cannot respect the length limit.
     *
     * @param list<Chunk> $chunks
     * @return list<string>
     */
    public static function warnings(array $chunks): array
    {
        $warnings = [];
        foreach ($chunks as $chunk) {
            if ($chunk->oversized) {
                $warnings[] = sprintf(
                    'Stützpunktabstand %s km zwischen Punkt %d und %d: größer als die Chunk-Grenze, die Berechnung kann scheitern. Bitte einen Stützpunkt ergänzen.',
                    number_format($chunk->gpxLengthM / 1000, 1, ',', ''),
                    $chunk->startIndex + 1,
                    $chunk->endIndex + 1,
                );
            }
        }

        return $warnings;
    }
}
