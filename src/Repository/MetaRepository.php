<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/** Key/value rows in meta (SCOPE_RESET section 5). */
final class MetaRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $key): ?string
    {
        $value = $this->db->fetchValue('SELECT value FROM meta WHERE key = ?', [$key]);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value): void
    {
        $this->db->execute(
            'INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value',
            [$key, $value],
        );
    }

    public function delete(string $key): void
    {
        $this->db->execute('DELETE FROM meta WHERE key = ?', [$key]);
    }
}