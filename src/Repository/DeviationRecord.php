<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\BoundingBox;

final class DeviationRecord
{
    /**
     * @param list<string> $refWaytags
     * @param list<string> $curWaytags
     */
    public function __construct(
        public readonly int $id,
        public readonly int $runId,
        public readonly ?int $findingId,
        public readonly string $kind,
        public readonly float $refFromM,
        public readonly float $refToM,
        public readonly float $refLengthM,
        public readonly float $curLengthM,
        public readonly float $deltaLengthM,
        public readonly float $maxDistanceM,
        public readonly string $refPart,
        public readonly string $curPart,
        public readonly string $bbox,
        public readonly array $refWaytags,
        public readonly array $curWaytags,
        public readonly string $severity,
        public readonly string $fingerprint,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'run_id'),
            Row::nullableInt($row, 'finding_id'),
            Row::string($row, 'kind'),
            Row::float($row, 'ref_from_m'),
            Row::float($row, 'ref_to_m'),
            Row::float($row, 'ref_length_m'),
            Row::float($row, 'cur_length_m'),
            Row::float($row, 'delta_length_m'),
            Row::float($row, 'max_distance_m'),
            Row::string($row, 'ref_part'),
            Row::string($row, 'cur_part'),
            Row::string($row, 'bbox'),
            array_values(array_map('strval', Row::json($row, 'ref_waytags'))),
            array_values(array_map('strval', Row::json($row, 'cur_waytags'))),
            Row::string($row, 'severity'),
            Row::string($row, 'fingerprint'),
        );
    }

    public function box(): BoundingBox
    {
        return BoundingBox::fromJson($this->bbox);
    }
}
