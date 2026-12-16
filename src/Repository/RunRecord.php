<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * One row of check_runs (checks and setup runs).
 */
final class RunRecord
{
    public const ACTIVE_STATES = ['queued', 'probing', 'routing', 'comparing', 'attributing'];

    /** @param array<array-key,mixed> $summary */
    public function __construct(
        public readonly int $id,
        public readonly int $routeId,
        public readonly ?int $referenceId,
        public readonly int $waypointSetId,
        public readonly string $trigger,
        public readonly string $status,
        public readonly ?string $outcome,
        public readonly string $queuedAt,
        public readonly ?string $startedAt,
        public readonly ?string $finishedAt,
        public readonly ?string $dataTimestamp,
        public readonly ?string $dataFingerprint,
        public readonly ?string $engineVersion,
        public readonly ?string $profileHash,
        public readonly int $chunksTotal,
        public readonly int $chunksDone,
        public readonly ?string $geometry,
        public readonly ?float $lengthM,
        public readonly ?string $waypointSnaps,
        public readonly ?string $errorClass,
        public readonly ?string $errorMessage,
        public readonly array $summary,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'route_id'),
            Row::nullableInt($row, 'reference_id'),
            Row::int($row, 'waypoint_set_id'),
            Row::string($row, 'trigger'),
            Row::string($row, 'status'),
            Row::nullableString($row, 'outcome'),
            Row::string($row, 'queued_at'),
            Row::nullableString($row, 'started_at'),
            Row::nullableString($row, 'finished_at'),
            Row::nullableString($row, 'data_timestamp'),
            Row::nullableString($row, 'data_fingerprint'),
            Row::nullableString($row, 'engine_version'),
            Row::nullableString($row, 'profile_hash'),
            Row::int($row, 'chunks_total'),
            Row::int($row, 'chunks_done'),
            Row::nullableString($row, 'geometry'),
            Row::nullableFloat($row, 'length_m'),
            Row::nullableString($row, 'waypoint_snaps'),
            Row::nullableString($row, 'error_class'),
            Row::nullableString($row, 'error_message'),
            Row::json($row, 'summary'),
        );
    }

    public function isSetup(): bool
    {
        return $this->trigger === 'setup';
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATES, true);
    }

    public function isManual(): bool
    {
        return $this->trigger === 'manual' || $this->trigger === 'recheck';
    }

    public function flag(string $key): bool
    {
        return ($this->summary[$key] ?? false) === true;
    }

    public function summaryInt(string $key, int $default = 0): int
    {
        $value = $this->summary[$key] ?? null;

        return is_int($value) ? $value : $default;
    }

    public function summaryString(string $key): ?string
    {
        $value = $this->summary[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
