<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\LatLon;
use App\Geo\Polyline;

/**
 * One OSM object change from an Overpass augmented diff (SPECIFICATION section 11.3).
 */
final class OsmChange
{
    /**
     * @param array<string,string> $oldTags
     * @param array<string,string> $newTags
     * @param list<LatLon> $oldGeometry
     * @param list<LatLon> $newGeometry
     * @param list<array{type:string,id:int,role:string}> $oldMembers
     * @param list<array{type:string,id:int,role:string}> $newMembers
     * @param list<int> $oldNdIds node ids referenced by the way (from <nd ref="…">)
     * @param list<int> $newNdIds
     */
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $action,
        public readonly ?int $oldVersion,
        public readonly ?int $newVersion,
        public readonly ?int $changeset,
        public readonly ?string $user,
        public readonly ?string $timestamp,
        public readonly array $oldTags,
        public readonly array $newTags,
        public readonly array $oldGeometry,
        public readonly array $newGeometry,
        public readonly array $oldMembers = [],
        public readonly array $newMembers = [],
        public readonly bool $visible = true,
        public readonly array $oldNdIds = [],
        public readonly array $newNdIds = [],
    ) {
    }

    public function encodedOldGeometry(): ?string
    {
        return $this->oldGeometry === [] ? null : Polyline::encode($this->oldGeometry);
    }

    public function encodedNewGeometry(): ?string
    {
        return $this->newGeometry === [] ? null : Polyline::encode($this->newGeometry);
    }
}