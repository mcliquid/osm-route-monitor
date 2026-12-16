<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\GeoMath;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Projection;
use App\Geo\Track;
use App\Geo\Xy;
use App\Routing\RoutingResult;
use App\Routing\WaySegment;
use InvalidArgumentException;

/**
 * Builds the reference (or a current routing pass) from the chunk results (SPECIFICATION sections 5.3, 5.4, 6.3).
 */
final class ReferenceBuilder
{
    /** Snap tolerance for waypoints at the start: max(snap_ref + 5 m, 30 m) with the setup default snap_ref = 30 m. */
    public const SNAP_THRESHOLD_M = 35.0;

    /** A following chunk repeats its first point if it is closer than this to the previous chunk's last point. */
    public const JOIN_TOLERANCE_M = 1.0;

    /**
     * Concatenates the chunk geometries and shifts the way segments by the length of the preceding chunks.
     *
     * Deviation from ARCHITECTURE section 6.3 (signature "assemble(results, plan)"): the chunk list is passed as well.
     * Without it the waypoints cannot be assigned to their chunk, which the snap search needs; the chunks are a
     * deterministic function of plan and config, but ReferenceBuilder should not need the config.
     *
     * Way segments are rescaled per chunk from the engine's track-length to Haversine metres of the chunk geometry
     * (BRouter's track-length is about 0.15 % longer), so that every position in the result refers to the same
     * Haversine axis as the geometry.
     *
     * @param list<RoutingResult> $chunkResults one result per chunk, in order
     * @param list<Chunk> $chunks
     * @param float|array<int,float> $snapThresholdM one threshold for all waypoints, or per waypoint index
     *        (checks use max(snap_ref + 5 m, 30 m) of each waypoint, section 6.3)
     */
    public static function assemble(array $chunkResults, WaypointPlan $plan, array $chunks, float|array $snapThresholdM = self::SNAP_THRESHOLD_M): AssembledRoute
    {
        self::validate($chunkResults, $plan, $chunks);

        /** @var list<LatLon> $geometry */
        $geometry = [];
        /** @var list<WaySegment> $segments */
        $segments = [];
        /** @var list<ChunkSpan> $spans */
        $spans = [];
        $position = 0.0;
        $engineLength = 0.0;
        $durationMs = 0;
        $bytes = 0;
        $engines = [];

        foreach ($chunkResults as $i => $result) {
            $startPosition = $position;
            $points = $result->geometry;
            if ($geometry !== [] && Haversine::distance($geometry[array_key_last($geometry)], $points[0]) < self::JOIN_TOLERANCE_M) {
                array_shift($points);
            }
            foreach ($points as $point) {
                if ($geometry !== []) {
                    $position += Haversine::distance($geometry[array_key_last($geometry)], $point);
                }
                $geometry[] = $point;
            }

            $ownLength = Haversine::length($result->geometry);
            $scale = $result->lengthM > 0.0 && $ownLength > 0.0 ? $ownLength / $result->lengthM : 1.0;
            if ($scale < 0.5 || $scale > 2.0) {
                $scale = 1.0;
            }
            foreach ($result->waySegments as $segment) {
                $segments[] = new WaySegment(
                    $startPosition + $segment->fromM * $scale,
                    $startPosition + $segment->toM * $scale,
                    $segment->waytags,
                );
            }

            $spans[] = new ChunkSpan($chunks[$i]->index, $startPosition, $position, $result->lengthM);
            $engineLength += $result->lengthM;
            $durationMs += $result->durationMs;
            $bytes += $result->responseBytes;
            $engines[$result->engineVersion] = true;
        }

        $track = new Track($geometry);
        $snaps = self::snaps($track, $plan, $chunks, $spans, $snapThresholdM);

        return new AssembledRoute(
            $geometry,
            $engineLength,
            $segments,
            $spans,
            $snaps,
            implode(' / ', array_keys($engines)),
            $durationMs,
            $bytes,
        );
    }

    /**
     * Section 5.3 "projection": every waypoint moves to its position on the route, so that the next routing pass
     * runs exactly through the chosen way. ref_pos_m is set; gpx_pos_m and the flags are kept.
     */
    public static function projectWaypoints(WaypointPlan $plan, AssembledRoute $route): WaypointPlan
    {
        if (count($route->snaps) !== $plan->count()) {
            throw new InvalidArgumentException('The route was not assembled for this waypoint plan.');
        }
        $waypoints = [];
        foreach ($plan->waypoints as $i => $waypoint) {
            $snap = $route->snaps[$i];
            $waypoints[] = $waypoint->withPoint($snap->point, $snap->refPosM);
        }

        return new WaypointPlan($waypoints);
    }

    /**
     * @param list<RoutingResult> $chunkResults
     * @param list<Chunk> $chunks
     */
    private static function validate(array $chunkResults, WaypointPlan $plan, array $chunks): void
    {
        if ($chunks === [] || count($chunks) !== count($chunkResults)) {
            throw new InvalidArgumentException('Exactly one routing result per chunk is required.');
        }
        $expectedStart = 0;
        foreach ($chunks as $chunk) {
            if ($chunk->startIndex !== $expectedStart || $chunk->endIndex <= $chunk->startIndex) {
                throw new InvalidArgumentException('Chunks must be consecutive and share their boundary waypoints.');
            }
            $expectedStart = $chunk->endIndex;
        }
        if ($expectedStart !== $plan->count() - 1) {
            throw new InvalidArgumentException('Chunks do not cover the whole waypoint plan.');
        }
        foreach ($chunkResults as $result) {
            if (count($result->geometry) < 2) {
                throw new InvalidArgumentException('A routing result needs at least two points.');
            }
        }
    }

    /**
     * Section 6.3: position of each waypoint on the route, never before its predecessor and within its chunk.
     * Interior waypoints take the first stretch of the route that comes within the threshold and follow it to the
     * local minimum; without such a stretch the nearest point of the chunk is used (matched = false).
     *
     * @param list<Chunk> $chunks
     * @param list<ChunkSpan> $spans
     * @param float|array<int,float> $threshold
     * @return list<WaypointSnap>
     */
    private static function snaps(Track $route, WaypointPlan $plan, array $chunks, array $spans, float|array $threshold): array
    {
        $projection = Projection::forPoints($route->points);
        $routeXy = $projection->toXyAll($route->points);

        $snaps = [];
        $previous = 0.0;
        foreach ($chunks as $i => $chunk) {
            $span = $spans[$i];
            if ($i === 0) {
                $snaps[] = self::boundarySnap(0, 0.0, $plan, $route);
            }
            for ($k = $chunk->startIndex + 1; $k < $chunk->endIndex; $k++) {
                $found = self::scan($route, $routeXy, $projection->toXy($plan->waypoints[$k]->point), max($previous, $span->startM), $span->endM, is_array($threshold) ? ($threshold[$k] ?? self::SNAP_THRESHOLD_M) : $threshold);
                $previous = $found['position'];
                $snaps[] = new WaypointSnap($k, $found['position'], $found['distance'], $route->pointAt($found['position']), $found['matched']);
            }
            $isLast = $i === count($chunks) - 1;
            $boundary = $isLast ? $route->length() : $span->endM;
            $snaps[] = self::boundarySnap($chunk->endIndex, $boundary, $plan, $route);
            $previous = $boundary;
        }

        return $snaps;
    }

    private static function boundarySnap(int $index, float $position, WaypointPlan $plan, Track $route): WaypointSnap
    {
        $point = $route->pointAt($position);

        return new WaypointSnap($index, $position, Haversine::distance($plan->waypoints[$index]->point, $point), $point, true);
    }

    /**
     * @param list<Xy> $routeXy
     * @return array{position:float,distance:float,matched:bool}
     */
    private static function scan(Track $route, array $routeXy, Xy $w, float $from, float $to, float $threshold): array
    {
        $segments = $route->count() - 1;
        $first = min($route->segmentAt($from), $segments - 1);
        $lastSegment = min($route->segmentAt($to), $segments - 1);

        $bestPosition = $from;
        $bestDistance = INF;
        $zonePosition = null;
        $zoneDistance = INF;
        for ($i = $first; $i <= $lastSegment; $i++) {
            $hit = GeoMath::pointSegment($w, $routeXy[$i], $routeXy[$i + 1]);
            $position = max($from, min($to, $route->positionOnSegment($i, $hit->t)));
            if ($hit->distance < $bestDistance) {
                $bestDistance = $hit->distance;
                $bestPosition = $position;
            }
            if ($hit->distance < $threshold) {
                if ($hit->distance < $zoneDistance) {
                    $zoneDistance = $hit->distance;
                    $zonePosition = $position;
                }
            } elseif ($zonePosition !== null) {
                break; // left the first stretch that came close: that stretch is the match
            }
        }

        if ($zonePosition !== null) {
            return ['position' => $zonePosition, 'distance' => $zoneDistance, 'matched' => true];
        }

        return ['position' => $bestPosition, 'distance' => $bestDistance, 'matched' => false];
    }
}
