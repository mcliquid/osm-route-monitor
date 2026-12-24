<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * Values for inserting a route (status 'draft').
 */
final class NewRoute
{
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $profile,
        public readonly int $checkIntervalDays,
        public readonly string $gpxOriginal,
        public readonly string $gpxSha256,
        public readonly string $gpxOriginalName,
        public readonly string $gpxGeometry,
        public readonly float $gpxLengthM,
        public readonly bool $isLoop,
        public readonly string $bboxJson,
        public readonly string $createdAt,
    ) {
    }
}
