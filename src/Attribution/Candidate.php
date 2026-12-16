<?php

declare(strict_types=1);

namespace App\Attribution;

/**
 * A ranked candidate change for a deviation (SPECIFICATION section 11.4).
 *
 * @phpstan-type TagDiff array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>}
 */
final class Candidate
{
    /**
     * @param TagDiff $tagDiff
     * @param list<string> $reasons
     */
    public function __construct(
        public readonly OsmChange $change,
        public readonly array $tagDiff,
        public readonly bool $geometryChanged,
        public readonly float $distanceM,
        public readonly float $score,
        public readonly array $reasons,
    ) {
    }
}
