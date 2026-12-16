<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Findings and their history (tables findings, finding_events). Events are never deleted.
 */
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
        string $kind,
        string $severity,
        string $title,
        float $refFromM,
        float $refToM,
        int $runId,
        int $deviationId,
        string $fingerprint,
        string $nowIso,
    ): int {
        $this->db->execute(
            "INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m, first_run_id,
                last_seen_run_id, latest_deviation_id, fingerprint, created_at, updated_at)
             VALUES (?, ?, ?, 'open', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$routeId, $referenceId, $kind, $severity, $title, round($refFromM, 1), round($refToM, 1), $runId, $runId, $deviationId, $fingerprint, $nowIso, $nowIso],
        );

        return $this->db->lastInsertId();
    }

    /**
     * Matching candidates (SPECIFICATION section 7.1): same route and reference, state open/accepted/ignored/osm_error,
     * or resolved not before $resolvedSinceIso.
     *
     * @return list<FindingRecord>
     */
    public function matchCandidates(int $routeId, int $referenceId, string $resolvedSinceIso): array
    {
        return $this->records(
            "SELECT * FROM findings WHERE route_id = ? AND reference_id = ?
               AND (state IN ('open','accepted','ignored','osm_error') OR (state = 'resolved' AND resolved_at >= ?))
             ORDER BY id",
            [$routeId, $referenceId, $resolvedSinceIso],
        );
    }

    /** New observation of the finding: interval, kind, severity and title follow the latest deviation. */
    public function observe(
        int $id,
        string $kind,
        string $severity,
        string $title,
        float $refFromM,
        float $refToM,
        int $runId,
        int $deviationId,
        string $fingerprint,
        string $nowIso,
    ): void {
        $this->db->execute(
            'UPDATE findings SET kind = ?, severity = ?, title = ?, ref_from_m = ?, ref_to_m = ?, last_seen_run_id = ?,
                latest_deviation_id = ?, fingerprint = ?, updated_at = ? WHERE id = ?',
            [$kind, $severity, $title, round($refFromM, 1), round($refToM, 1), $runId, $deviationId, $fingerprint, $nowIso, $id],
        );
    }

    /** Only the "last seen" pointers move; the finding keeps the interval of the deviation it was reported with. */
    public function touchSeen(int $id, int $runId, int $deviationId, string $nowIso): void
    {
        $this->db->execute(
            'UPDATE findings SET last_seen_run_id = ?, latest_deviation_id = ?, updated_at = ? WHERE id = ?',
            [$runId, $deviationId, $nowIso, $id],
        );
    }

    public function setState(int $id, string $state, string $nowIso, ?string $ignoreUntil = null): void
    {
        $this->db->execute(
            'UPDATE findings SET state = ?, ignore_until = ?, resolved_run_id = NULL, resolved_at = NULL, updated_at = ? WHERE id = ?',
            [$state, $ignoreUntil, $nowIso, $id],
        );
    }

    public function resolve(int $id, int $runId, string $nowIso): void
    {
        $this->db->execute(
            "UPDATE findings SET state = 'resolved', resolved_run_id = ?, resolved_at = ?, ignore_until = NULL, updated_at = ? WHERE id = ?",
            [$runId, $nowIso, $nowIso, $id],
        );
    }

    public function setNotifiedDeviation(int $id, int $deviationId): void
    {
        $this->db->execute('UPDATE findings SET notified_deviation_id = ? WHERE id = ?', [$deviationId, $id]);
    }

    public function setLikelyCause(int $id, string $cause): void
    {
        $this->db->execute('UPDATE findings SET likely_cause = ? WHERE id = ?', [$cause, $id]);
    }

    /**
     * Findings of the route that belong to another reference and are neither resolved nor superseded.
     *
     * @return list<FindingRecord>
     */
    public function supersedable(int $routeId, int $newReferenceId): array
    {
        return $this->records(
            "SELECT * FROM findings WHERE route_id = ? AND reference_id <> ? AND state NOT IN ('resolved','superseded') ORDER BY id",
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

    /** @return array<int,array{major:int,minor:int}> open findings (open, osm_error) per route */
    public function openCounts(): array
    {
        $counts = [];
        $rows = $this->db->fetchAll(
            "SELECT route_id, severity, COUNT(*) AS n FROM findings WHERE state IN ('open','osm_error') GROUP BY route_id, severity",
        );
        foreach ($rows as $row) {
            $route = Row::int($row, 'route_id');
            $counts[$route] ??= ['major' => 0, 'minor' => 0];
            $counts[$route][Row::string($row, 'severity') === 'major' ? 'major' : 'minor'] += Row::int($row, 'n');
        }

        return $counts;
    }

    /** @param array<array-key,mixed>|null $data */
    public function addEvent(
        int $findingId,
        string $at,
        string $type,
        ?string $fromState,
        ?string $toState,
        string $actor,
        ?int $runId,
        string $note = '',
        ?array $data = null,
    ): int {
        $this->db->execute(
            'INSERT INTO finding_events (finding_id, at, type, from_state, to_state, actor, run_id, note, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$findingId, $at, $type, $fromState, $toState, $actor, $runId, mb_substr($note, 0, 2000), $data === null ? null : Row::encode($data)],
        );

        return $this->db->lastInsertId();
    }

    public function hasEvent(int $findingId, int $runId, string $type): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM finding_events WHERE finding_id = ? AND run_id = ? AND type = ? LIMIT 1',
            [$findingId, $runId, $type],
        ) !== null;
    }

    /** @return list<FindingEventRecord> chronological */
    public function events(int $findingId): array
    {
        return array_map(
            static fn (array $row): FindingEventRecord => FindingEventRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM finding_events WHERE finding_id = ? ORDER BY at, id', [$findingId]),
        );
    }

    /** @return list<FindingEventRecord> */
    public function eventsForRun(int $runId): array
    {
        return array_map(
            static fn (array $row): FindingEventRecord => FindingEventRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM finding_events WHERE run_id = ? ORDER BY id', [$runId]),
        );
    }

    /**
     * Newest feed events (SPECIFICATION section 12.2) with the finding and its route name.
     *
     * @param list<string> $types
     * @return list<array{event:FindingEventRecord,finding:FindingRecord,route_name:string}>
     */
    public function feedEvents(array $types, bool $includeGeometryShift, int $limit): array
    {
        $placeholders = implode(',', array_fill(0, count($types), '?'));
        $rows = $this->db->fetchAll(
            'SELECT e.id AS e_id, e.finding_id AS e_finding_id, e.at AS e_at, e.type AS e_type, e.from_state AS e_from_state,
                    e.to_state AS e_to_state, e.actor AS e_actor, e.run_id AS e_run_id, e.note AS e_note, e.data AS e_data,
                    f.*, r.name AS route_name
             FROM finding_events e JOIN findings f ON f.id = e.finding_id JOIN routes r ON r.id = f.route_id
             WHERE e.type IN (' . $placeholders . ')' . ($includeGeometryShift ? '' : " AND f.kind <> 'geometry_shift'") . '
             ORDER BY e.id DESC LIMIT ' . max(1, $limit),
            $types,
        );

        $out = [];
        foreach ($rows as $row) {
            $event = [];
            foreach (['id', 'finding_id', 'at', 'type', 'from_state', 'to_state', 'actor', 'run_id', 'note', 'data'] as $key) {
                $event[$key] = $row['e_' . $key] ?? null;
            }
            $out[] = [
                'event' => FindingEventRecord::fromRow($event),
                'finding' => FindingRecord::fromRow($row),
                'route_name' => Row::string($row, 'route_name'),
            ];
        }

        return $out;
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
    private function records(string $sql, array $params): array
    {
        return array_map(static fn (array $row): FindingRecord => FindingRecord::fromRow($row), $this->db->fetchAll($sql, $params));
    }
}
