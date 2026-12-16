<?php

declare(strict_types=1);

namespace App\Repository;

final class ChunkRecord
{
    public function __construct(
        public readonly int $id,
        public readonly int $runId,
        public readonly int $chunkIndex,
        public readonly int $wpFrom,
        public readonly int $wpTo,
        public readonly string $status,
        public readonly int $attempts,
        public readonly ?string $nextAttemptAt,
        public readonly ?int $httpStatus,
        public readonly ?string $errorMessage,
        public readonly ?string $errorClass,
        public readonly ?string $geometry,
        public readonly ?string $waySegments,
        public readonly ?string $engineVersion,
        public readonly ?int $durationMs,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'run_id'),
            Row::int($row, 'chunk_index'),
            Row::int($row, 'wp_from'),
            Row::int($row, 'wp_to'),
            Row::string($row, 'status'),
            Row::int($row, 'attempts'),
            Row::nullableString($row, 'next_attempt_at'),
            Row::nullableInt($row, 'http_status'),
            Row::nullableString($row, 'error_message'),
            Row::nullableString($row, 'error_class'),
            Row::nullableString($row, 'geometry'),
            Row::nullableString($row, 'way_segments'),
            Row::nullableString($row, 'engine_version'),
            Row::nullableInt($row, 'duration_ms'),
        );
    }

    public function isDone(): bool
    {
        return $this->status === 'done';
    }
}
