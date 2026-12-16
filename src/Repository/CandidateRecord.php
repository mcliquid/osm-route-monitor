<?php

declare(strict_types=1);

namespace App\Repository;

final class CandidateRecord
{
    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $tagDiff
     * @param list<string> $reasons
     */
    public function __construct(
        public readonly int $id,
        public readonly int $attributionId,
        public readonly string $osmType,
        public readonly int $osmId,
        public readonly string $action,
        public readonly ?int $oldVersion,
        public readonly ?int $newVersion,
        public readonly ?int $changesetId,
        public readonly ?string $osmUser,
        public readonly ?string $changedAt,
        public readonly array $tagDiff,
        public readonly bool $geometryChanged,
        /** encoded polylines (precision 6), several parts separated by a space */
        public readonly ?string $oldGeometry,
        public readonly ?string $newGeometry,
        public readonly float $distanceM,
        public readonly float $score,
        public readonly array $reasons,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $diff = Row::json($row, 'tag_diff');
        $changed = [];
        foreach (is_array($diff['changed'] ?? null) ? $diff['changed'] : [] as $key => $pair) {
            if (is_array($pair) && count($pair) === 2) {
                $changed[(string) $key] = [(string) array_values($pair)[0], (string) array_values($pair)[1]];
            }
        }

        return new self(
            Row::int($row, 'id'),
            Row::int($row, 'attribution_id'),
            Row::string($row, 'osm_type'),
            Row::int($row, 'osm_id'),
            Row::string($row, 'action'),
            Row::nullableInt($row, 'old_version'),
            Row::nullableInt($row, 'new_version'),
            Row::nullableInt($row, 'changeset_id'),
            Row::nullableString($row, 'osm_user'),
            Row::nullableString($row, 'changed_at'),
            [
                'added' => self::stringMap($diff['added'] ?? []),
                'removed' => self::stringMap($diff['removed'] ?? []),
                'changed' => $changed,
            ],
            Row::int($row, 'geometry_changed') === 1,
            Row::nullableString($row, 'old_geometry'),
            Row::nullableString($row, 'new_geometry'),
            Row::float($row, 'distance_m'),
            Row::float($row, 'score'),
            array_values(array_map('strval', Row::json($row, 'reasons'))),
        );
    }

    /** @return array<string,string> */
    private static function stringMap(mixed $value): array
    {
        $out = [];
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $out[(string) $key] = is_scalar($item) ? (string) $item : '';
            }
        }

        return $out;
    }
}
