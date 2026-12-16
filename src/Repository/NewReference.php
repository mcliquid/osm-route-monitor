<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * Values of a new reference candidate (all JSON already encoded).
 */
final class NewReference
{
    public function __construct(
        public readonly int $routeId,
        public readonly int $waypointSetId,
        public readonly string $geometry,
        public readonly float $lengthM,
        public readonly string $chunksJson,
        public readonly string $waySegmentsJson,
        public readonly string $snapsJson,
        public readonly string $gpxDivergenceJson,
        public readonly string $engineVersion,
        public readonly string $profile,
        public readonly ?string $profileHash,
        public readonly ?string $dataTimestamp,
        public readonly ?string $dataFingerprint,
        public readonly ?int $createdRunId,
        public readonly string $createdAt,
    ) {
    }
}
