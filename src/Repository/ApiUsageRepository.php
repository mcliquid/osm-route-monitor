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
        unset($usageKey);

        return (int) $this->db->fetchValue('SELECT requests FROM api_usage WHERE day = ?', [$day]);
    }

    public function add(string $day, string $usageKey, int $requests, int $bytes, int $errors): void
    {
        unset($usageKey, $bytes);
        $this->db->execute(
            'INSERT INTO api_usage (day, requests, errors) VALUES (?, ?, ?)
             ON CONFLICT(day) DO UPDATE SET
                requests = requests + excluded.requests,
                errors = errors + excluded.errors',
            [$day, $requests, $errors],
        );
    }

    /** @return array{requests:int,bytes:int,errors:int} */
    public function totals(string $day, string $usageKey): array
    {
        unset($usageKey);
        $row = $this->db->fetchOne('SELECT requests, errors FROM api_usage WHERE day = ?', [$day]);

        return [
            'requests' => (int) ($row['requests'] ?? 0),
            'bytes' => 0,
            'errors' => (int) ($row['errors'] ?? 0),
        ];
    }
}