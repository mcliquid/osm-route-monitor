<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * Typed access to a fetched database row (PDO returns mixed values).
 */
final class Row
{
    /** @param array<string,mixed> $row */
    public static function int(array $row, string $key): int
    {
        return (int) ($row[$key] ?? 0);
    }

    /** @param array<string,mixed> $row */
    public static function nullableInt(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        return $value === null ? null : (int) $value;
    }

    /** @param array<string,mixed> $row */
    public static function float(array $row, string $key): float
    {
        return (float) ($row[$key] ?? 0.0);
    }

    /** @param array<string,mixed> $row */
    public static function nullableFloat(array $row, string $key): ?float
    {
        $value = $row[$key] ?? null;

        return $value === null ? null : (float) $value;
    }

    /** @param array<string,mixed> $row */
    public static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string,mixed> $row */
    public static function nullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return $value === null || !is_scalar($value) ? null : (string) $value;
    }

    /**
     * Decodes a JSON column into an array; invalid or empty JSON yields [].
     *
     * @param array<string,mixed> $row
     * @return array<array-key,mixed>
     */
    public static function json(array $row, string $key): array
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<array-key,mixed> $data */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
