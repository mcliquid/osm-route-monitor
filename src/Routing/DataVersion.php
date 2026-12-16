<?php

declare(strict_types=1);

namespace App\Routing;

use DateTimeImmutable;

final class DataVersion
{
    public function __construct(
        /** e.g. "E0_N35.rd5@2026-12-16T00:03:00Z"; several tiles are joined with ",", sorted */
        public readonly string $fingerprint,
        /** best estimate of the OSM data state (oldest tile timestamp minus the snapshot lag) */
        public readonly ?DateTimeImmutable $snapshotTime,
    ) {
    }
}
