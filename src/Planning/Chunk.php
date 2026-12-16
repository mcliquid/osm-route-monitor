<?php

declare(strict_types=1);

namespace App\Planning;

/**
 * One routing request: waypoints startIndex..endIndex (inclusive). Neighbouring chunks share their boundary point.
 */
final class Chunk
{
    public function __construct(
        public readonly int $index,
        public readonly int $startIndex,
        public readonly int $endIndex,
        public readonly float $gpxLengthM,
        /** a single leg longer than chunk.max_length_m: it cannot be split further */
        public readonly bool $oversized = false,
    ) {
    }

    public function pointCount(): int
    {
        return $this->endIndex - $this->startIndex + 1;
    }

    /** @return array{index:int,start:int,end:int,gpx_length_m:float,oversized:int} */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'start' => $this->startIndex,
            'end' => $this->endIndex,
            'gpx_length_m' => round($this->gpxLengthM, 1),
            'oversized' => $this->oversized ? 1 : 0,
        ];
    }

    /** @param array<array-key,mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            (int) ($row['index'] ?? 0),
            (int) ($row['start'] ?? 0),
            (int) ($row['end'] ?? 0),
            (float) ($row['gpx_length_m'] ?? 0),
            !empty($row['oversized']),
        );
    }
}
