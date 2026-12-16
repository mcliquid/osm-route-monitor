<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Leases in table locks (SPECIFICATION section 9): a lock can only be taken over once it has expired.
 */
final class LockRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function tryAcquire(string $name, string $owner, string $nowIso, string $expiresIso): bool
    {
        return $this->db->transaction(function () use ($name, $owner, $nowIso, $expiresIso): bool {
            $this->db->execute(
                'INSERT INTO locks (name, owner, acquired_at, expires_at) VALUES (?, ?, ?, ?)
                 ON CONFLICT(name) DO UPDATE SET owner = excluded.owner, acquired_at = excluded.acquired_at, expires_at = excluded.expires_at
                 WHERE locks.expires_at < ?',
                [$name, $owner, $nowIso, $expiresIso, $nowIso],
            );

            return $this->db->fetchValue('SELECT owner FROM locks WHERE name = ?', [$name]) === $owner;
        }, true);
    }

    public function renew(string $name, string $owner, string $expiresIso): bool
    {
        return $this->db->execute('UPDATE locks SET expires_at = ? WHERE name = ? AND owner = ?', [$expiresIso, $name, $owner]) > 0;
    }

    public function release(string $name, string $owner): void
    {
        $this->db->execute('DELETE FROM locks WHERE name = ? AND owner = ?', [$name, $owner]);
    }
}
