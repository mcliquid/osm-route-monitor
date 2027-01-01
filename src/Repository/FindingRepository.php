<?php

declare(strict_types=1);

namespace App\Repository;

use App\Attribution\CauseResult;
use App\Compare\Deviation;
use App\Db\Database;

/** Findings (table findings). */
final class FindingRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?FindingRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM findings WHERE id = ?', [$id]);

        return $row === null ? null : FindingRecord::fromRow($row);
    }

    public function insert(
        int $routeId,
        int $referenceId,
        Deviation $deviation,
        int $runId,
        string $nowIso,
        bool $mailPending,
    ): int {
        $this->db->execute(
            "INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m,
                ref_geometry, cur_geometry, delta_length_m, max_distance_m, fingerprint, mail_pending,
                first_run_id, last_seen_run_id, created_at, updated_at)
             VALUES (?, ?, ?, 'open', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $routeId,
                $referenceId,
                $deviation->kind,
                $deviation->severity,
                $deviation->title,
                round($deviation->refFromM, 1),
                round($deviation->refToM, 1),
                $deviation->refPart,
                $deviation->curPart,
                round($deviation->deltaLengthM(), 1),
                round($deviation->maxDistanceM, 1),
                $deviation->fingerprint(),
                $mailPending ? 1 : 0,
                $runId,
                $runId,
                $nowIso,
                $nowIso,
            ],
        );

        return $this->db->lastInsertId();
    }

    /**
     * @return list<FindingRecord>
     */
    public function matchCandidates(int $routeId, int $referenceId, string $resolvedSinceIso): array
    {
        return $this->records(
            "SELECT * FROM findings WHERE route_id = ? AND reference_id = ?
               AND (state IN ('open','ignored') OR (state = 'resolved' AND updated_at >= ?))
             ORDER BY id",
            [$routeId, $referenceId, $resolvedSinceIso],
        );
    }

    public function observe(
        FindingRecord $finding,
        Deviation $deviation,
        int $runId,
        string $nowIso,
        bool $mailPending,
    ): void {
        $this->db->execute(
            'UPDATE findings SET kind = ?, severity = ?, title = ?, ref_from_m = ?, ref_to_m = ?,
                ref_geometry = ?, cur_geometry = ?, delta_length_m = ?, max_distance_m = ?, fingerprint = ?,
                last_seen_run_id = ?, mail_pending = CASE WHEN ? = 1 THEN 1 ELSE mail_pending END, updated_at = ?
             WHERE id = ?',
            [
                $deviation->kind,
                $deviation->severity,
                $deviation->title,
                round($deviation->refFromM, 1),
                round($deviation->refToM, 1),
                $deviation->refPart,
                $deviation->curPart,
                round($deviation->deltaLengthM(), 1),
                round($deviation->maxDistanceM, 1),
                $deviation->fingerprint(),
                $runId,
                $mailPending ? 1 : 0,
                $nowIso,
                $finding->id,
            ],
        );
    }

    public function touchSeen(int $id, int $runId, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET last_seen_run_id = ?, updated_at = ? WHERE id = ?',
            [$runId, $nowIso, $id],
        );
    }

    public function setState(int $id, string $state, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET state = ?, resolved_run_id = NULL, updated_at = ? WHERE id = ?',
            [$state, $nowIso, $id],
        );
    }

    public function saveCause(int $id, string $json, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET cause = ?, updated_at = ? WHERE id = ?',
            [$json, $nowIso, $id],
        );
    }

    public function clearCause(int $id): void
    {
        $this->db->execute('UPDATE findings SET cause = NULL WHERE id = ?', [$id]);
    }

    public function claimCauseInvestigation(int $id, string $scopeKey, string $nowIso): bool
    {
        $running = CauseResult::encode([
            'scope_key' => $scopeKey,
            'status' => CauseResult::STATUS_RUNNING,
            'analyzed_at' => $nowIso,
        ]);

        return $this->db->execute(
            "UPDATE findings SET cause = ? WHERE id = ? AND (
                cause IS NULL OR cause = '' OR
                json_extract(cause, '$.scope_key') <> ? OR
                (json_extract(cause, '$.status') = 'running' AND json_extract(cause, '$.scope_key') = ?) OR
                json_extract(cause, '$.status') NOT IN ('ok','empty','running')
            )",
            [$running, $id, $scopeKey, $scopeKey],
        ) > 0;
    }

    public function setNote(int $id, string $note, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET note = ?, updated_at = ? WHERE id = ?',
            [mb_substr($note, 0, 2000), $nowIso, $id],
        );
    }

    public function resolve(int $id, ?int $runId, string $nowIso, bool $mailPending): void
    {
        $this->db->execute(
            "UPDATE findings SET state = 'resolved', resolved_run_id = ?, mail_pending = ?, updated_at = ? WHERE id = ?",
            [$runId, $mailPending ? 1 : 0, $nowIso, $id],
        );
    }

    /** @return list<int> */
    public function runIdsWithPendingMail(int $limit = 20): array
    {
        $ids = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT last_seen_run_id AS run_id FROM findings WHERE mail_pending = 1 ORDER BY last_seen_run_id LIMIT ' . max(1, $limit),
        ) as $row) {
            $ids[] = Row::int($row, 'run_id');
        }

        return $ids;
    }

    /** @return list<FindingRecord> */
    public function mailPendingForRun(int $runId): array
    {
        return $this->records(
            'SELECT * FROM findings WHERE mail_pending = 1 AND last_seen_run_id = ? ORDER BY id',
            [$runId],
        );
    }

    public function markMailed(int $id, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET mail_pending = 0, last_reported_at = ?, updated_at = ? WHERE id = ?',
            [$nowIso, $nowIso, $id],
        );
    }

    public function clearMailPendingForRun(int $runId): void
    {
        $this->db->execute('UPDATE findings SET mail_pending = 0 WHERE last_seen_run_id = ? AND mail_pending = 1', [$runId]);
    }

    public function countForRoute(int $routeId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]);
    }

    /**
     * @return list<FindingRecord>
     */
    public function supersedable(int $routeId, int $newReferenceId): array
    {
        return $this->records(
            "SELECT * FROM findings WHERE route_id = ? AND reference_id <> ? AND state IN ('open','ignored') ORDER BY id",
            [$routeId, $newReferenceId],
        );
    }

    /**
     * @param list<string> $states empty = all
     * @return list<FindingRecord> newest first
     */
    public function forRoute(int $routeId, array $states = [], int $limit = 200): array
    {
        [$where, $params] = self::stateFilter($states);

        return $this->records(
            'SELECT * FROM findings WHERE route_id = ?' . $where . ' ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, $limit),
            [$routeId, ...$params],
        );
    }

    /**
     * @param list<string> $states empty = all
     * @return list<array{finding:FindingRecord,route_name:string}> newest first
     */
    public function listWithRoute(array $states = [], int $limit = 200): array
    {
        [$where, $params] = self::stateFilter($states, 'f.');
        $rows = $this->db->fetchAll(
            'SELECT f.*, r.name AS route_name FROM findings f JOIN routes r ON r.id = f.route_id WHERE r.deleted_at IS NULL'
            . $where . ' ORDER BY f.updated_at DESC, f.id DESC LIMIT ' . max(1, $limit),
            $params,
        );

        return array_map(
            static fn (array $row): array => ['finding' => FindingRecord::fromRow($row), 'route_name' => Row::string($row, 'route_name')],
            $rows,
        );
    }

    /** @return array<int,array{major:int,minor:int}> open findings per route */
    public function openCounts(): array
    {
        $counts = [];
        $rows = $this->db->fetchAll(
            "SELECT route_id, severity, COUNT(*) AS n FROM findings WHERE state = 'open' GROUP BY route_id, severity",
        );
        foreach ($rows as $row) {
            $route = Row::int($row, 'route_id');
            $counts[$route] ??= ['major' => 0, 'minor' => 0];
            $counts[$route][Row::string($row, 'severity') === 'major' ? 'major' : 'minor'] += Row::int($row, 'n');
        }

        return $counts;
    }

    /**
     * @param list<string> $states
     * @return array{0:string,1:list<string>}
     */
    private static function stateFilter(array $states, string $prefix = ''): array
    {
        if ($states === []) {
            return ['', []];
        }

        return [' AND ' . $prefix . 'state IN (' . implode(',', array_fill(0, count($states), '?')) . ')', $states];
    }

    /**
     * @param array<int|string,scalar|null> $params
     * @return list<FindingRecord>
     */
    private function records(string $sql, array $params = []): array
    {
        return array_map(static fn (array $row): FindingRecord => FindingRecord::fromRow($row), $this->db->fetchAll($sql, $params));
    }
}