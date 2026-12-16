<?php

declare(strict_types=1);

namespace App\Repository;

final class FindingRecord
{
    public function __construct(
        public readonly int $id,
        public readonly int $routeId,
        public readonly int $referenceId,
        public readonly string $kind,
        public readonly string $state,
        public readonly string $severity,
        public readonly string $title,
        public readonly float $refFromM,
        public readonly float $refToM,
        public readonly int $firstRunId,
        public readonly int $lastSeenRunId,
        public readonly ?int $resolvedRunId,
        public readonly ?int $latestDeviationId,
        public readonly string $fingerprint,
        public readonly ?int $notifiedDeviationId,
        public readonly ?string $ignoreUntil,
        public readonly ?string $resolvedAt,
        public readonly string $likelyCause,
        public readonly string $createdAt,
        public readonly string $updatedAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'route_id'),
            Row::int($row, 'reference_id'),
            Row::string($row, 'kind'),
            Row::string($row, 'state'),
            Row::string($row, 'severity'),
            Row::string($row, 'title'),
            Row::float($row, 'ref_from_m'),
            Row::float($row, 'ref_to_m'),
            Row::int($row, 'first_run_id'),
            Row::int($row, 'last_seen_run_id'),
            Row::nullableInt($row, 'resolved_run_id'),
            Row::nullableInt($row, 'latest_deviation_id'),
            Row::string($row, 'fingerprint'),
            Row::nullableInt($row, 'notified_deviation_id'),
            Row::nullableString($row, 'ignore_until'),
            Row::nullableString($row, 'resolved_at'),
            Row::string($row, 'likely_cause'),
            Row::string($row, 'created_at'),
            Row::string($row, 'updated_at'),
        );
    }
}
