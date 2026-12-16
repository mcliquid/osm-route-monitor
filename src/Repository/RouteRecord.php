<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * One row of the routes table.
 */
final class RouteRecord
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $description,
        public readonly string $status,
        public readonly string $profile,
        public readonly int $checkIntervalDays,
        public readonly ?string $nextCheckAt,
        public readonly ?string $lastCheckAt,
        public readonly ?int $lastRunId,
        public readonly ?int $currentReferenceId,
        public readonly string $gpxPath,
        public readonly string $gpxSha256,
        public readonly string $gpxOriginalName,
        public readonly string $gpxGeometry,
        public readonly float $gpxLengthM,
        public readonly bool $isLoop,
        public readonly string $bbox,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        public readonly ?string $deletedAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['description'],
            (string) $row['status'],
            (string) $row['profile'],
            (int) $row['check_interval_days'],
            self::nullableString($row['next_check_at']),
            self::nullableString($row['last_check_at']),
            $row['last_run_id'] === null ? null : (int) $row['last_run_id'],
            $row['current_reference_id'] === null ? null : (int) $row['current_reference_id'],
            (string) $row['gpx_path'],
            (string) $row['gpx_sha256'],
            (string) $row['gpx_original_name'],
            (string) $row['gpx_geometry'],
            (float) $row['gpx_length_m'],
            (int) $row['is_loop'] === 1,
            (string) $row['bbox'],
            (string) $row['created_at'],
            (string) $row['updated_at'],
            self::nullableString($row['deleted_at']),
        );
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
