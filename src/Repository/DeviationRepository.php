<?php

declare(strict_types=1);

namespace App\Repository;

use App\Compare\Deviation;
use App\Db\Database;

final class DeviationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function insert(int $runId, Deviation $d): int
    {
        $this->db->execute(
            'INSERT INTO deviations (run_id, kind, ref_from_m, ref_to_m, ref_length_m, cur_length_m, delta_length_m, max_distance_m,
                ref_part, cur_part, bbox, ref_waytags, cur_waytags, severity, fingerprint)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $runId,
                $d->kind,
                round($d->refFromM, 1),
                round($d->refToM, 1),
                round($d->refLengthM(), 1),
                round($d->curLengthM(), 1),
                round($d->deltaLengthM(), 1),
                round($d->maxDistanceM, 1),
                $d->refPart,
                $d->curPart,
                $d->bbox->toJson(),
                Row::encode($d->refWaytags),
                Row::encode($d->curWaytags),
                $d->severity,
                $d->fingerprint(),
            ],
        );

        return $this->db->lastInsertId();
    }

    public function setFinding(int $deviationId, int $findingId): void
    {
        $this->db->execute('UPDATE deviations SET finding_id = ? WHERE id = ?', [$findingId, $deviationId]);
    }

    public function find(int $id): ?DeviationRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM deviations WHERE id = ?', [$id]);

        return $row === null ? null : DeviationRecord::fromRow($row);
    }

    /** @return list<DeviationRecord> */
    public function forRun(int $runId): array
    {
        return array_map(
            static fn (array $row): DeviationRecord => DeviationRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM deviations WHERE run_id = ? ORDER BY ref_from_m, id', [$runId]),
        );
    }

    /** @return list<DeviationRecord> oldest first */
    public function forFinding(int $findingId): array
    {
        return array_map(
            static fn (array $row): DeviationRecord => DeviationRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM deviations WHERE finding_id = ? ORDER BY id', [$findingId]),
        );
    }

    public function firstForFinding(int $findingId): ?DeviationRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM deviations WHERE finding_id = ? ORDER BY id LIMIT 1', [$findingId]);

        return $row === null ? null : DeviationRecord::fromRow($row);
    }

    public function countForRun(int $runId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM deviations WHERE run_id = ?', [$runId]);
    }
}
