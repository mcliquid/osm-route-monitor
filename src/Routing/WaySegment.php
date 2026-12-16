<?php

declare(strict_types=1);

namespace App\Routing;

/**
 * A stretch of the routed way with constant way tags, positions in metres along the result geometry.
 */
final class WaySegment
{
    public function __construct(
        public readonly float $fromM,
        public readonly float $toM,
        public readonly string $waytags,
    ) {
    }

    /** @return array{0:float,1:float,2:string} compact storage form [from_m, to_m, waytags] */
    public function toArray(): array
    {
        return [round($this->fromM, 1), round($this->toM, 1), $this->waytags];
    }

    /** @param array<array-key,mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self((float) ($row[0] ?? 0), (float) ($row[1] ?? 0), (string) ($row[2] ?? ''));
    }
}
