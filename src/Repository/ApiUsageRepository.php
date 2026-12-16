<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

final class ApiUsageRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function requests(string $day, string $usageKey): int
    {
        return (int) $this->db->fetchValue(
            'SELECT requests FROM api_usage WHERE day = ? AND provider = ?',
            [$day, $usageKey],
        );
    }

    public function add(string $day, string $usageKey, int $requests, int $bytes, int $errors): void
    {
        $this->db->execute(
            'INSERT INTO api_usage (day, provider, requests, bytes, errors) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(day, provider) DO UPDATE SET
                requests = requests + excluded.requests,
                bytes = bytes + excluded.bytes,
                errors = errors + excluded.errors',
            [$day, $usageKey, $requests, $bytes, $errors],
        );
    }

    /** @return array{requests:int,bytes:int,errors:int} */
    public function totals(string $day, string $usageKey): array
    {
        $row = $this->db->fetchOne(
            'SELECT requests, bytes, errors FROM api_usage WHERE day = ? AND provider = ?',
            [$day, $usageKey],
        );

        return [
            'requests' => (int) ($row['requests'] ?? 0),
            'bytes' => (int) ($row['bytes'] ?? 0),
            'errors' => (int) ($row['errors'] ?? 0),
        ];
    }
}
