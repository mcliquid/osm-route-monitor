<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\BoundingBox;

final class AttributionRecord
{
    public function __construct(
        public readonly int $id,
        public readonly int $deviationId,
        public readonly string $status,
        public readonly string $t1,
        public readonly string $t2,
        public readonly string $bbox,
        public readonly string $queryHash,
        public readonly int $attempts,
        public readonly ?string $nextAttemptAt,
        public readonly ?string $fetchedAt,
        public readonly ?string $errorMessage,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'deviation_id'),
            Row::string($row, 'status'),
            Row::string($row, 't1'),
            Row::string($row, 't2'),
            Row::string($row, 'bbox'),
            Row::string($row, 'query_hash'),
            Row::int($row, 'attempts'),
            Row::nullableString($row, 'next_attempt_at'),
            Row::nullableString($row, 'fetched_at'),
            Row::nullableString($row, 'error_message'),
        );
    }

    public function box(): ?BoundingBox
    {
        try {
            return BoundingBox::fromJson($this->bbox);
        } catch (\Throwable) {
            return null;
        }
    }
}
