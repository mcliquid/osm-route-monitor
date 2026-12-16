<?php

declare(strict_types=1);

namespace App\Planning;

use App\Geo\LatLon;
use App\Geo\Track;
use App\Routing\WaySegment;

/**
 * The chunk results of one routing pass as a single route.
 */
final class AssembledRoute
{
    private ?Track $track = null;

    /**
     * @param list<LatLon> $geometry
     * @param list<WaySegment> $waySegments positions in metres along $geometry
     * @param list<ChunkSpan> $chunkSpans
     * @param list<WaypointSnap> $snaps one per waypoint
     */
    public function __construct(
        public readonly array $geometry,
        /** sum of the engine lengths (track-length) of all chunks */
        public readonly float $lengthM,
        public readonly array $waySegments,
        public readonly array $chunkSpans,
        public readonly array $snaps,
        public readonly string $engineVersion,
        public readonly int $durationMs,
        public readonly int $responseBytes,
    ) {
    }

    public function track(): Track
    {
        return $this->track ??= new Track($this->geometry);
    }

    /** Haversine length of the geometry; positions of way segments, chunk spans and snaps refer to it. */
    public function geometryLengthM(): float
    {
        return $this->track()->length();
    }
}
