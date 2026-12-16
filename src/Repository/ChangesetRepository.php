<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Cache of changeset metadata (table changesets). Closed changesets never change and are never fetched again.
 */
final class ChangesetRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?ChangesetRecord
    {
        $row = $this->db->fetchOne('SELECT * FROM changesets WHERE id = ?', [$id]);

        return $row === null ? null : ChangesetRecord::fromRow($row);
    }

    /**
     * @param list<int> $ids
     * @return array<int,ChangesetRecord>
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll('SELECT * FROM changesets WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $out = [];
        foreach ($rows as $row) {
            $record = ChangesetRecord::fromRow($row);
            $out[$record->id] = $record;
        }

        return $out;
    }

    public function save(ChangesetRecord $c): void
    {
        $this->db->execute(
            'INSERT INTO changesets (id, osm_user, created_at, closed_at, comment, source, created_by, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET osm_user = excluded.osm_user, created_at = excluded.created_at, closed_at = excluded.closed_at,
                comment = excluded.comment, source = excluded.source, created_by = excluded.created_by, fetched_at = excluded.fetched_at',
            [$c->id, $c->user, $c->createdAt, $c->closedAt, $c->comment, $c->source, $c->createdBy, $c->fetchedAt],
        );
    }
}
