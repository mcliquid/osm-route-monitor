<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

final class ApiUsageRepository
{
    /** Usage keys stored in meta instead of api_usage (do not affect BRouter totals). */
    private const META_KEYS = ['overpass', 'osm_api'];

    public function __construct(
        private readonly Database $db,
        private readonly MetaRepository $meta,
    ) {
    }

    public function requests(string $day, string $usageKey): int
    {
        if (in_array($usageKey, self::META_KEYS, true)) {
            return (int) ($this->meta->get('usage.' . $usageKey . '.' . $day) ?? 0);
        }

        return (int) $this->db->fetchValue('SELECT requests FROM api_usage WHERE day = ?', [$day]);
    }

    public function add(string $day, string $usageKey, int $requests, int $bytes, int $errors): void
    {
        unset($bytes);
        if (in_array($usageKey, self::META_KEYS, true)) {
            if ($requests !== 0) {
                $key = 'usage.' . $usageKey . '.' . $day;
                $current = (int) ($this->meta->get($key) ?? 0);
                $this->meta->set($key, (string) ($current + $requests));
            }
            if ($errors !== 0) {
                $key = 'usage_errors.' . $usageKey . '.' . $day;
                $current = (int) ($this->meta->get($key) ?? 0);
                $this->meta->set($key, (string) ($current + $errors));
            }

            return;
        }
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
        if (in_array($usageKey, self::META_KEYS, true)) {
            return [
                'requests' => $this->requests($day, $usageKey),
                'bytes' => 0,
                'errors' => (int) ($this->meta->get('usage_errors.' . $usageKey . '.' . $day) ?? 0),
            ];
        }
        $row = $this->db->fetchOne('SELECT requests, errors FROM api_usage WHERE day = ?', [$day]);

        return [
            'requests' => (int) ($row['requests'] ?? 0),
            'bytes' => 0,
            'errors' => (int) ($row['errors'] ?? 0),
        ];
    }
}