<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\AdiffParser;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\TestCase;

final class AdiffParserTest extends TestCase
{
    /** T-ATTR-01 */
    public function testModifyAccessYieldsTagDiffAndHighScoreGeometry(): void
    {
        $changes = AdiffParser::parse(Fixtures::read('overpass/adiff_modify_access.xml'));

        self::assertCount(1, $changes);
        $c = $changes[0];
        self::assertSame('modify', $c->action);
        self::assertSame('way', $c->type);
        self::assertSame(1001, $c->id);
        self::assertSame(['highway' => 'secondary', 'name' => 'Testweg'], $c->oldTags);
        self::assertSame('no', $c->newTags['access'] ?? null);
        self::assertCount(3, $c->oldGeometry);
        self::assertCount(3, $c->newGeometry);
        self::assertEqualsWithDelta(GeoFactory::ORIGIN_LAT, $c->newGeometry[0]->lat, 0.001);
        self::assertEqualsWithDelta(GeoFactory::ORIGIN_LON, $c->newGeometry[0]->lon, 0.001);
    }

    /** T-ATTR-02 */
    public function testDeleteWayKeepsOldGeometry(): void
    {
        $changes = AdiffParser::parse(Fixtures::read('overpass/adiff_delete_way.xml'));

        self::assertCount(1, $changes);
        $c = $changes[0];
        self::assertSame('delete', $c->action);
        self::assertSame('way', $c->type);
        self::assertSame(2002, $c->id);
        self::assertSame('residential', $c->oldTags['highway'] ?? null);
        self::assertCount(3, $c->oldGeometry);
        self::assertNotNull($c->encodedOldGeometry());
        self::assertSame([], $c->newGeometry);
    }

    public function testCreateAndRestrictionFixturesParse(): void
    {
        $created = AdiffParser::parse(Fixtures::read('overpass/adiff_create_way.xml'));
        self::assertCount(1, $created);
        self::assertSame('create', $created[0]->action);
        self::assertSame('path', $created[0]->newTags['highway'] ?? null);

        $restriction = AdiffParser::parse(Fixtures::read('overpass/adiff_restriction.xml'));
        self::assertCount(1, $restriction);
        self::assertSame('relation', $restriction[0]->type);
        self::assertSame('restriction', $restriction[0]->newTags['type'] ?? null);
    }

    /** T-ATTR-12 */
    public function testLargeAdiffStreamsWithBoundedMemory(): void
    {
        $chunk = Fixtures::read('overpass/adiff_modify_access.xml');
        $action = '';
        if (preg_match('#<action type="modify">.*?</action>#s', $chunk, $m) === 1) {
            $action = $m[0];
        }
        self::assertNotSame('', $action);

        $xml = '<?xml version="1.0"?><osm version="0.6">';
        $target = 10 * 1024 * 1024;
        while (strlen($xml) < $target) {
            $xml .= $action;
        }
        $xml .= '</osm>';
        self::assertGreaterThanOrEqual($target, strlen($xml));

        $before = memory_get_usage(true);
        $count = 0;
        foreach (AdiffParser::each($xml) as $change) {
            $count++;
            unset($change);
        }
        $used = memory_get_usage(true) - $before;

        self::assertGreaterThan(100, $count);
        self::assertLessThan(64 * 1024 * 1024, $used, 'streaming parse must stay under 64 MB');
    }

    public function testDoctypeIsRejected(): void
    {
        $this->expectException(\App\Support\ValidationException::class);
        AdiffParser::parse('<!DOCTYPE osm [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><osm>&xxe;</osm>');
    }
}
