<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Log of manual checks for the limits of SPECIFICATION section 8.2.
 */
final class ManualCheckRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function add(int $routeId, string $atIso): void
    {
        $this->db->execute('INSERT INTO manual_checks (route_id, at) VALUES (?, ?)', [$routeId, $atIso]);
    }

    public function countForRouteSince(int $routeId, string $sinceIso): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM manual_checks WHERE route_id = ? AND at >= ?', [$routeId, $sinceIso]);
    }

    public function countSince(string $sinceIso): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM manual_checks WHERE at >= ?', [$sinceIso]);
    }

    public function lastForRoute(int $routeId): ?string
    {
        $value = $this->db->fetchValue('SELECT MAX(at) FROM manual_checks WHERE route_id = ?', [$routeId]);

        return is_string($value) ? $value : null;
    }
}
