<?php

declare(strict_types=1);

namespace App\Planning;

/**
 * Where the result of one chunk lies on the assembled route (metres along the assembled geometry).
 */
final class ChunkSpan
{
    public function __construct(
        public readonly int $chunkIndex,
        public readonly float $startM,
        public readonly float $endM,
        /** length reported by the routing engine for this chunk (track-length) */
        public readonly float $engineLengthM,
    ) {
    }

    /** @return array{chunk:int,start_m:float,end_m:float,engine_length_m:float} */
    public function toArray(): array
    {
        return [
            'chunk' => $this->chunkIndex,
            'start_m' => round($this->startM, 1),
            'end_m' => round($this->endM, 1),
            'engine_length_m' => round($this->engineLengthM, 1),
        ];
    }
}
