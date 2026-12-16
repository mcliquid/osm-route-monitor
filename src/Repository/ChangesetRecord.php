<?php

declare(strict_types=1);

namespace App\Repository;

final class ChangesetRecord
{
    public function __construct(
        public readonly int $id,
        public readonly ?string $user,
        public readonly ?string $createdAt,
        public readonly ?string $closedAt,
        public readonly ?string $comment,
        public readonly ?string $source,
        public readonly ?string $createdBy,
        public readonly string $fetchedAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::nullableString($row, 'osm_user'),
            Row::nullableString($row, 'created_at'),
            Row::nullableString($row, 'closed_at'),
            Row::nullableString($row, 'comment'),
            Row::nullableString($row, 'source'),
            Row::nullableString($row, 'created_by'),
            Row::string($row, 'fetched_at'),
        );
    }
}
