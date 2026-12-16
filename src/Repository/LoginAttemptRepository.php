<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

final class LoginAttemptRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function record(string $ipHash, string $atIso, bool $success): void
    {
        $this->db->execute(
            'INSERT INTO login_attempts (ip_hash, at, success) VALUES (?, ?, ?)',
            [$ipHash, $atIso, $success ? 1 : 0],
        );
    }

    public function countFailuresSince(string $ipHash, string $sinceIso): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_hash = ? AND success = 0 AND at >= ?',
            [$ipHash, $sinceIso],
        );
    }

    public function purgeOlderThan(string $beforeIso): void
    {
        $this->db->execute('DELETE FROM login_attempts WHERE at < ?', [$beforeIso]);
    }
}
