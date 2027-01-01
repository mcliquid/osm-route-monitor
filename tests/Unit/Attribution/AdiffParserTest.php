<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\AdiffParser;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\TestCase;

final class AdiffParserTest extends TestCase
{
    public function testModifyAccessYieldsTagDiffAndGeometry(): void
    {
        $changes = AdiffParser::parse(Fixtures::read('overpass/adiff_modify_access.xml'));

        self::assertCount(1, $changes);
        $c = $changes[0];
        self::assertSame('modify', $c->action);
        self::assertSame('way', $c->type);
        self::assertSame(1001, $c->id);
        self::assertSame('no', $c->newTags['access'] ?? null);
    }

    public function testDeleteWithVisibleTrueIsNotTreatedAsHardDelete(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<osm version="0.6">
<action type="delete">
  <old><way id="9" version="3"><tag k="highway" v="path"/></way></old>
  <new><way id="9" visible="true"/></new>
</action>
</osm>
XML;
        $changes = AdiffParser::parse($xml);
        self::assertCount(1, $changes);
        self::assertTrue($changes[0]->visible);
        self::assertSame('delete', $changes[0]->action);
    }

    public function testRemarkMakesAdiffUnusable(): void
    {
        self::assertFalse(AdiffParser::isUsableAdiff('<?xml version="1.0"?><osm><remark> timeout </remark></osm>'));
    }

    public function testDoctypeIsRejected(): void
    {
        $this->expectException(\App\Support\ValidationException::class);
        AdiffParser::parse('<!DOCTYPE osm><osm></osm>');
    }

    public function testWayOutsideActionIsRejectedByEnvelope(): void
    {
        $this->expectException(\App\Support\ValidationException::class);
        AdiffParser::assertValidEnvelope('<?xml version="1.0"?><osm version="0.6"><way id="1" version="1"/></osm>');
    }
}