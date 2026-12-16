<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\LinkBuilder;
use App\Geo\BoundingBox;
use App\Geo\LatLon;
use PHPUnit\Framework\TestCase;

/** T-ATTR-11 */
final class LinkBuilderTest extends TestCase
{
    public function testObjectHistoryChangesetOsmchaAdiff(): void
    {
        self::assertSame('https://www.openstreetmap.org/way/1001', LinkBuilder::object('way', 1001));
        self::assertSame('https://www.openstreetmap.org/way/1001/history', LinkBuilder::history('way', 1001));
        self::assertSame('https://www.openstreetmap.org/changeset/123', LinkBuilder::changeset(123));
        self::assertSame('https://osmcha.org/changesets/123', LinkBuilder::osmcha(123));
        self::assertSame('https://adiffs.osmcha.org/changesets/123.adiff', LinkBuilder::adiff(123));
    }

    public function testJosmLinks(): void
    {
        $box = new BoundingBox(39.5, 2.8, 39.7, 3.0);
        $zoom = LinkBuilder::josmLoadAndZoom($box, ['w1001', 'n45']);
        self::assertStringStartsWith('http://127.0.0.1:8111/load_and_zoom?', $zoom);
        self::assertStringContainsString('left=2.800000', $zoom);
        self::assertStringContainsString('right=3.000000', $zoom);
        self::assertStringContainsString('top=39.700000', $zoom);
        self::assertStringContainsString('bottom=39.500000', $zoom);
        self::assertStringContainsString('select=' . rawurlencode('w1001,n45'), $zoom);

        self::assertSame(
            'http://127.0.0.1:8111/load_object?new_layer=false&objects=' . rawurlencode('w1001'),
            LinkBuilder::josmLoadObject('way', 1001),
        );
    }

    public function testIdEditorOsmMapAndBrouterWeb(): void
    {
        $center = new LatLon(39.60, 2.90);
        self::assertSame(
            'https://www.openstreetmap.org/edit?editor=id#map=17/39.600000/2.900000',
            LinkBuilder::idEditor($center),
        );
        self::assertSame(
            'https://www.openstreetmap.org/#map=17/39.600000/2.900000',
            LinkBuilder::osmMap($center),
        );

        $points = [new LatLon(39.60, 2.90), new LatLon(39.61, 2.91)];
        $url = LinkBuilder::brouterWeb($points, 'fastbike', $center);
        self::assertStringStartsWith('https://brouter.de/brouter-web/#map=13/39.600000/2.900000/standard&lonlats=', $url);
        self::assertStringContainsString(rawurlencode('2.900000,39.600000;2.910000,39.610000'), $url);
        self::assertStringContainsString('profile=fastbike', $url);
    }
}
