<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\OverpassQuery;
use App\Geo\BoundingBox;
use PHPUnit\Framework\TestCase;

final class OverpassQueryTest extends TestCase
{
    /** T-ATTR-04 */
    public function testQueryTextMatchesSpecification(): void
    {
        $box = new BoundingBox(39.5, 2.8, 39.7, 3.0);
        $ql = OverpassQuery::build('2027-01-01T00:00:00Z', '2027-01-10T12:00:00Z', $box, 60, 67108864);

        self::assertStringContainsString('[out:xml][timeout:60][maxsize:67108864][adiff:"2027-01-01T00:00:00Z","2027-01-10T12:00:00Z"];', $ql);
        self::assertStringContainsString('way["highway"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('way["route"="ferry"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('node["barrier"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('node["access"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('node["bicycle"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('relation["type"="restriction"](39.500000,2.800000,39.700000,3.000000);', $ql);
        self::assertStringContainsString('out geom meta;', $ql);
    }

    public function testHashIsStable(): void
    {
        $a = OverpassQuery::hash('[1,2,3,4]', 't1', 't2');
        $b = OverpassQuery::hash('[1,2,3,4]', 't1', 't2');
        $c = OverpassQuery::hash('[1,2,3,4]', 't1', 't3');
        self::assertSame($a, $b);
        self::assertNotSame($a, $c);
        self::assertSame(64, strlen($a));
    }
}
