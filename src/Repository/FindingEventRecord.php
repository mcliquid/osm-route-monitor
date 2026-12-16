<?php

declare(strict_types=1);

namespace App\Repository;

final class FindingEventRecord
{
    /** @param array<array-key,mixed> $data */
    public function __construct(
        public readonly int $id,
        public readonly int $findingId,
        public readonly string $at,
        public readonly string $type,
        public readonly ?string $fromState,
        public readonly ?string $toState,
        public readonly string $actor,
        public readonly ?int $runId,
        public readonly string $note,
        public readonly array $data,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'finding_id'),
            Row::string($row, 'at'),
            Row::string($row, 'type'),
            Row::nullableString($row, 'from_state'),
            Row::nullableString($row, 'to_state'),
            Row::string($row, 'actor'),
            Row::nullableInt($row, 'run_id'),
            Row::string($row, 'note'),
            Row::json($row, 'data'),
        );
    }
}
