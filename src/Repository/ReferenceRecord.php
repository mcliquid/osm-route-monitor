<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Planning\Chunk;
use App\Routing\WaySegment;

/**
 * One row of reference_routes (candidate, confirmed, superseded or discarded).
 */
final class ReferenceRecord
{
    /**
     * @param list<array<string,mixed>> $chunks [{"index","wp_from","wp_to","ref_from_m","ref_to_m","gpx_length_m","oversized"}]
     * @param list<array<array-key,mixed>> $waySegments compact [from_m, to_m, waytags]
     * @param list<array<string,mixed>> $snaps [{"index","ref_pos_m","distance_m","matched"}]
     * @param list<array<string,mixed>> $gpxDivergence
     */
    public function __construct(
        public readonly int $id,
        public readonly int $routeId,
        public readonly int $waypointSetId,
        public readonly string $status,
        public readonly string $geometry,
        public readonly float $lengthM,
        public readonly array $chunks,
        public readonly array $waySegments,
        public readonly array $snaps,
        public readonly array $gpxDivergence,
        public readonly string $engineVersion,
        public readonly string $profile,
        public readonly ?string $profileHash,
        public readonly ?string $dataTimestamp,
        public readonly ?string $dataFingerprint,
        public readonly ?int $createdRunId,
        public readonly string $createdAt,
        public readonly ?string $confirmedAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'route_id'),
            Row::int($row, 'waypoint_set_id'),
            Row::string($row, 'status'),
            Row::string($row, 'geometry'),
            Row::float($row, 'length_m'),
            self::listOfArrays(Row::json($row, 'chunks')),
            self::listOfArrays(Row::json($row, 'way_segments')),
            self::listOfArrays(Row::json($row, 'waypoint_snaps')),
            self::listOfArrays(Row::json($row, 'gpx_divergence')),
            Row::string($row, 'engine_version'),
            Row::string($row, 'profile'),
            Row::nullableString($row, 'profile_hash'),
            Row::nullableString($row, 'data_timestamp'),
            Row::nullableString($row, 'data_fingerprint'),
            Row::nullableInt($row, 'created_run_id'),
            Row::string($row, 'created_at'),
            Row::nullableString($row, 'confirmed_at'),
        );
    }

    /** @return list<LatLon> */
    public function points(): array
    {
        return Polyline::decode($this->geometry);
    }

    /** @return list<Chunk> */
    public function chunkList(): array
    {
        $chunks = [];
        foreach ($this->chunks as $row) {
            $chunks[] = new Chunk(
                (int) ($row['index'] ?? 0),
                (int) ($row['wp_from'] ?? 0),
                (int) ($row['wp_to'] ?? 0),
                (float) ($row['gpx_length_m'] ?? 0),
                !empty($row['oversized']),
            );
        }

        return $chunks;
    }

    /** @return list<WaySegment> */
    public function waySegmentList(): array
    {
        return array_map(static fn (array $row): WaySegment => WaySegment::fromArray($row), $this->waySegments);
    }

    /** Position of waypoint $index on the reference geometry. */
    public function waypointPosition(int $index): float
    {
        foreach ($this->snaps as $snap) {
            if ((int) ($snap['index'] ?? -1) === $index) {
                return (float) ($snap['ref_pos_m'] ?? 0);
            }
        }

        return 0.0;
    }

    /**
     * @param array<array-key,mixed> $data
     * @return list<array<array-key,mixed>>
     */
    private static function listOfArrays(array $data): array
    {
        $out = [];
        foreach ($data as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        /** @var list<array<string,mixed>> $out */
        return $out;
    }
}
