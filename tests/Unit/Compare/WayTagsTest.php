<?php

declare(strict_types=1);

namespace App\Tests\Unit\Compare;

use App\Compare\WayTags;
use App\Routing\WaySegment;
use PHPUnit\Framework\TestCase;

/** CA-15: dominance by highway value length, not full tag string. */
final class WayTagsTest extends TestCase
{
    public function testLeadingHighwayByLengthMatchesBermiExample(): void
    {
        $refSegments = [
            new WaySegment(0.0, 1947.0, 'highway=residential surface=asphalt'),
            new WaySegment(1947.0, 2862.0, 'highway=unclassified'),
            new WaySegment(2862.0, 3074.0, 'highway=service'),
        ];
        $curSegments = [
            new WaySegment(0.0, 1630.0, 'highway=path surface=gravel'),
            new WaySegment(1630.0, 3227.0, 'highway=secondary lit=yes'),
            new WaySegment(3227.0, 3296.0, 'highway=cycleway'),
        ];
        $ref = WayTags::valuesByLength($refSegments, 0.0, 3074.0, 'highway');
        self::assertSame('residential', $ref[0]);
        $cur = WayTags::valuesByLength($curSegments, 0.0, 3296.0, 'highway');
        self::assertSame('path', $cur[0]);
    }
}