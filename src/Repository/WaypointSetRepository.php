<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use App\Planning\WaypointPlan;

/**
 * Waypoints are stored on the run row (JSON). This helper keeps the old call sites readable.
 */
final class WaypointSetRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function planForRun(int $runId): WaypointPlan
    {
        $json = $this->db->fetchValue('SELECT waypoints FROM runs WHERE id = ?', [$runId]);
        if (!is_string($json) || $json === '') {
            throw new \RuntimeException('Run has no waypoints: ' . $runId);
        }

        return WaypointPlan::fromJson($json);
    }

    public function findForRun(int $runId): WaypointSetRecord
    {
        return new WaypointSetRecord($runId, $this->planForRun($runId));
    }

    /** @deprecated use findForRun */
    public function find(int $runId): ?WaypointSetRecord
    {
        $row = $this->db->fetchOne('SELECT id FROM runs WHERE id = ?', [$runId]);

        return $row === null ? null : $this->findForRun($runId);
    }

    public function writeRunWaypoints(int $runId, WaypointPlan $plan): void
    {
        $this->db->execute('UPDATE runs SET waypoints = ? WHERE id = ?', [$plan->toJson(), $runId]);
    }
}