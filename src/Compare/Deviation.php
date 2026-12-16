<?php

declare(strict_types=1);

namespace App\Compare;

use App\Geo\BoundingBox;

/**
 * One deviation found in a run (an observation; table deviations). Positions are metres along the whole
 * reference (ref*) or the whole current routing (cur*).
 */
final class Deviation
{
    public const KINDS = ['detour', 'geometry_shift', 'waypoint_shift', 'routing_failure'];

    /**
     * @param list<string> $refWaytags dominant way tags of the reference part (max. 3)
     * @param list<string> $curWaytags
     * @param array<string,list<string>> $refTagValues highway/surface values on the reference part
     * @param array<string,list<string>> $curTagValues
     */
    public function __construct(
        public readonly string $kind,
        public readonly float $refFromM,
        public readonly float $refToM,
        public readonly float $curFromM,
        public readonly float $curToM,
        public readonly float $maxDistanceM,
        /** encoded polylines incl. 100 m context ('' if there is no current geometry) */
        public readonly string $refPart,
        public readonly string $curPart,
        public readonly BoundingBox $bbox,
        public readonly array $refWaytags,
        public readonly array $curWaytags,
        public readonly array $refTagValues = [],
        public readonly array $curTagValues = [],
        public readonly ?int $waypointIndex = null,
        public readonly bool $waypointUnmatched = false,
        public readonly string $severity = 'minor',
        public readonly string $title = '',
    ) {
    }

    public function refLengthM(): float
    {
        return $this->refToM - $this->refFromM;
    }

    public function curLengthM(): float
    {
        return $this->curToM - $this->curFromM;
    }

    public function deltaLengthM(): float
    {
        return $this->curLengthM() - $this->refLengthM();
    }

    public function fingerprint(): string
    {
        return Fingerprint::of($this->kind, $this->refFromM, $this->refToM);
    }

    public function classified(string $kind, string $severity, string $title): self
    {
        return new self(
            $kind,
            $this->refFromM,
            $this->refToM,
            $this->curFromM,
            $this->curToM,
            $this->maxDistanceM,
            $this->refPart,
            $this->curPart,
            $this->bbox,
            $this->refWaytags,
            $this->curWaytags,
            $this->refTagValues,
            $this->curTagValues,
            $this->waypointIndex,
            $this->waypointUnmatched,
            $severity,
            $title,
        );
    }
}
