<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use App\Support\Time;
use DateTimeImmutable;

/**
 * Small response cache (table http_cache): data-version probes (6 h) and profile hashes (24 h).
 * The cached value is an arbitrary string, stored gzip-compressed and base64-encoded
 * (text-safe, so no binary parameters are needed with PDO).
 */
final class HttpCacheRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $key, DateTimeImmutable $now): ?string
    {
        $row = $this->db->fetchOne('SELECT body, expires_at FROM http_cache WHERE cache_key = ?', [self::hash($key)]);
        if ($row === null || !is_string($row['expires_at']) || Time::parse($row['expires_at']) <= $now) {
            return null;
        }
        $body = $row['body'];
        if (!is_string($body)) {
            return null;
        }
        $decoded = base64_decode($body, true);
        $plain = $decoded === false ? false : gzuncompress($decoded);

        return $plain === false ? null : $plain;
    }

    public function put(string $key, string $label, string $value, DateTimeImmutable $now, int $ttlS): void
    {
        $this->db->execute(
            "INSERT INTO http_cache (cache_key, url, status, headers, body, fetched_at, expires_at)
             VALUES (?, ?, 200, '{}', ?, ?, ?)
             ON CONFLICT(cache_key) DO UPDATE SET
                url = excluded.url, body = excluded.body, fetched_at = excluded.fetched_at, expires_at = excluded.expires_at",
            [
                self::hash($key),
                $label,
                base64_encode(gzcompress($value, 6) ?: ''),
                Time::iso($now),
                Time::iso($now->modify('+' . $ttlS . ' seconds')),
            ],
        );
    }

    public function purgeExpired(DateTimeImmutable $now): int
    {
        return $this->db->execute('DELETE FROM http_cache WHERE expires_at <= ?', [Time::iso($now)]);
    }

    public function remove(string $key): void
    {
        $this->db->execute('DELETE FROM http_cache WHERE cache_key = ?', [self::hash($key)]);
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
