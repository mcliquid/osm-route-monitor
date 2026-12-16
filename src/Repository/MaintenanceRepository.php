<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use PDO;
use Throwable;

/**
 * Bookkeeping of daily maintenance tasks (table maintenance) and the SQLite operations behind backups.
 */
final class MaintenanceRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function lastRun(string $task): ?string
    {
        $value = $this->db->fetchValue('SELECT last_run_at FROM maintenance WHERE task = ?', [$task]);

        return is_string($value) ? $value : null;
    }

    public function mark(string $task, string $atIso): void
    {
        $this->db->execute(
            'INSERT INTO maintenance (task, last_run_at) VALUES (?, ?) ON CONFLICT(task) DO UPDATE SET last_run_at = excluded.last_run_at',
            [$task, $atIso],
        );
    }

    /** Consistent copy of the whole database (the target must not exist). */
    public function vacuumInto(string $path): void
    {
        $this->db->execute('VACUUM INTO ?', [$path]);
    }

    /** PRAGMA integrity_check on a database file (e.g. a fresh backup). */
    public static function integrityOk(string $path): bool
    {
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $statement = $pdo->query('PRAGMA integrity_check');
            $result = $statement === false ? false : $statement->fetchColumn();
            $statement = null;
            $pdo = null;

            return $result === 'ok';
        } catch (Throwable) {
            return false;
        }
    }

    /** Deletes login attempts older than the given time (they only matter for the 15-minute throttle). */
    public function purgeLoginAttempts(string $beforeIso): int
    {
        return $this->db->execute('DELETE FROM login_attempts WHERE at < ?', [$beforeIso]);
    }
}
