<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * One row of runs (checks and setup runs).
 */
final class RunRecord
{
    public const ACTIVE_STATES = ['waiting', 'running'];

    /** @param array<array-key,mixed> $summary */
    public function __construct(
        public readonly int $id,
        public readonly int $routeId,
        public readonly ?int $referenceId,
        public readonly string $kind,
        public readonly string $trigger,
        public readonly string $waypointsJson,
        public readonly int $pass,
        public readonly string $status,
        public readonly ?string $outcome,
        public readonly int $localAttempts,
        public readonly ?string $engineVersion,
        public readonly ?string $profileHash,
        public readonly int $chunksTotal,
        public readonly int $chunksDone,
        public readonly ?string $errorMessage,
        public readonly string $queuedAt,
        public readonly ?string $startedAt,
        public readonly ?string $finishedAt,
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
            Row::string($row, 'kind'),
            Row::string($row, 'trigger'),
            Row::string($row, 'waypoints'),
            Row::int($row, 'pass'),
            Row::string($row, 'status'),
            Row::nullableString($row, 'outcome'),
            Row::int($row, 'local_attempts'),
            Row::nullableString($row, 'engine_version'),
            Row::nullableString($row, 'profile_hash'),
            Row::int($row, 'chunks_total'),
            Row::int($row, 'chunks_done'),
            Row::nullableString($row, 'error_message'),
            Row::string($row, 'queued_at'),
            Row::nullableString($row, 'started_at'),
            Row::nullableString($row, 'finished_at'),
            Row::json($row, 'summary'),
        );
    }

    public function isSetup(): bool
    {
        return $this->kind === 'setup' || $this->trigger === 'setup';
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATES, true);
    }

    public function isManual(): bool
    {
        return $this->trigger === 'manual';
    }

    public function phase(): string
    {
        $phase = $this->summary['phase'] ?? 'route';

        return is_string($phase) ? $phase : 'route';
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

    public function geometry(): ?string
    {
        $value = $this->summary['geometry'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Routed length from stored run summary (null until routing has finished assembling). */
    public function lengthM(): ?float
    {
        $value = $this->summary['length_m'] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /** True while this run still needs BRouter chunk requests (compare phase excluded). */
    public function routingPending(): bool
    {
        if (!in_array($this->status, self::ACTIVE_STATES, true)) {
            return false;
        }
        if ($this->phase() === 'compare') {
            return false;
        }

        return $this->status === 'waiting' || $this->chunksDone < $this->chunksTotal;
    }
}