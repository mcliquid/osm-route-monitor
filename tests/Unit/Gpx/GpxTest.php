<?php

declare(strict_types=1);

namespace App\Tests\Unit\Gpx;

use App\Geo\Haversine;
use App\Gpx\GpxLimits;
use App\Gpx\GpxParser;
use App\Gpx\GpxValidator;
use App\Gpx\GpxWriter;
use App\Support\ValidationException;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GpxTest extends TestCase
{
    private function validator(?GpxLimits $limits = null): GpxValidator
    {
        return new GpxValidator($limits ?? new GpxLimits());
    }

    /** T-GPX-01 */
    #[DataProvider('formats')]
    public function testParsesGpx11Gpx10AndRouteOnly(string $fixture, int $expectedPoints, float $expectedLengthM): void
    {
        $import = $this->validator()->validate(Fixtures::read($fixture));

        self::assertSame($expectedPoints, $import->rawPointCount);
        self::assertEqualsWithDelta($expectedLengthM, $import->lengthM, 5.0);
        self::assertSame(hash('sha256', Fixtures::read($fixture)), $import->sha256);
    }

    /** @return array<string,array{string,int,float}> */
    public static function formats(): array
    {
        return [
            'GPX 1.1 trk' => ['gpx/simple_line.gpx', 301, 3000.0],
            'GPX 1.0 trk' => ['gpx/gpx10.gpx', 201, 2000.0],
            'rte only' => ['gpx/route_only.gpx', 41, 2000.0],
        ];
    }

    /** T-GPX-02 */
    public function testMultipleSegmentsAreChainedWithGapWarning(): void
    {
        $import = $this->validator()->validate(Fixtures::read('gpx/multi_segment_gap.gpx'));

        self::assertSame(402, $import->rawPointCount);
        self::assertEqualsWithDelta(4800.0, $import->lengthM, 5.0);
        self::assertCount(1, $import->warnings);
        self::assertStringContainsString('Lücke von 800 m', $import->warnings[0]);
    }

    public function testTrackPointsWinOverRoutePoints(): void
    {
        $line = GeoFactory::line(2000.0, 100.0);
        $xml = GeoFactory::gpxRouteOnly(array_slice($line, 0, 5));
        $xml = str_replace('</gpx>', '  <trk><trkseg><trkpt lat="39.6" lon="2.9"/><trkpt lat="39.62" lon="2.9"/></trkseg></trk>' . "\n</gpx>", $xml);

        $parsed = (new GpxParser())->parse($xml);

        self::assertSame(2, $parsed->pointCount());
    }

    /** T-GPX-03 */
    #[DataProvider('hostileFiles')]
    public function testDoctypeIsRejectedWithoutReadingFilesOrExpandingEntities(string $fixture): void
    {
        $start = microtime(true);
        try {
            $this->validator()->validate(Fixtures::read($fixture));
            self::fail('DOCTYPE must be rejected');
        } catch (ValidationException $e) {
            self::assertSame(GpxParser::MSG_DOCTYPE, $e->getMessage());
            self::assertStringNotContainsString('root:', $e->getMessage());
        }
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    /** @return array<string,array{string}> */
    public static function hostileFiles(): array
    {
        return ['xxe' => ['gpx/xxe.gpx'], 'billion laughs' => ['gpx/billion_laughs.gpx']];
    }

    public function testDoctypeIsRejectedCaseInsensitivelyAfterBomAndInUtf16(): void
    {
        $xml = "\xEF\xBB\xBF  \n<?xml version=\"1.0\"?>\n<!doctype gpx><gpx><trk><trkseg><trkpt lat=\"1\" lon=\"1\"/></trkseg></trk></gpx>";
        $utf16 = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE gpx><gpx/>', 'UTF-16LE', 'UTF-8');

        foreach ([$xml, "\xFF\xFE" . $utf16] as $content) {
            try {
                (new GpxParser())->parse($content);
                self::fail('DOCTYPE must be rejected');
            } catch (ValidationException $e) {
                self::assertSame(GpxParser::MSG_DOCTYPE, $e->getMessage());
            }
        }
    }

    /** T-GPX-04 */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputsGiveGermanMessages(string $content, ?GpxLimits $limits, string $expected): void
    {
        try {
            $this->validator($limits)->validate($content);
            self::fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    /** @return array<string,array{string,?GpxLimits,string}> */
    public static function invalidInputs(): array
    {
        $line = GeoFactory::line(3000.0);
        $short = GeoFactory::line(500.0);

        return [
            'not gpx root' => [Fixtures::read('gpx/not_gpx.xml'), null, 'keine GPX-Datei'],
            'empty' => [Fixtures::read('gpx/empty.gpx'), null, 'leer'],
            'not xml' => ['das ist kein xml', null, 'kein gültiges XML'],
            'truncated xml' => ['<gpx><trk><trkseg><trkpt lat="1" lon="1"/>', null, 'kein gültiges XML'],
            'undefined entity' => ['<gpx><name>&xxe;</name></gpx>', null, 'kein gültiges XML'],
            'bad coordinates' => [Fixtures::read('gpx/bad_coords.gpx'), null, 'Ungültige Koordinaten bei Punkt 4.'],
            'non numeric' => [str_replace('lat="39', 'lat="abc', GeoFactory::gpx11([$line])), null, 'Ungültige Koordinaten bei Punkt 1.'],
            'missing lon' => ['<gpx><trk><trkseg><trkpt lat="1"/></trkseg></trk></gpx>', null, 'Ungültige Koordinaten bei Punkt 1.'],
            'lon out of range' => ['<gpx><trk><trkseg><trkpt lat="1" lon="181"/></trkseg></trk></gpx>', null, 'Ungültige Koordinaten'],
            'too many points' => [GeoFactory::gpx11([$line]), new GpxLimits(maxPoints: 100), 'zu viele Punkte (maximal 100)'],
            'too many bytes' => [GeoFactory::gpx11([$line]), new GpxLimits(maxBytes: 1000), 'größer als erlaubt'],
            'no points' => ['<gpx><trk><trkseg/></trk></gpx>', null, 'keine Track- oder Routenpunkte'],
            'one point' => ['<gpx><trk><trkseg><trkpt lat="1" lon="1"/></trkseg></trk></gpx>', null, 'weniger als 2 Punkte'],
            'shorter than 1 km' => [GeoFactory::gpx11([$short]), null, 'kürzer als 1 km'],
            'longer than max' => [GeoFactory::gpx11([$line]), new GpxLimits(maxLengthM: 2000.0), 'länger als 2 km'],
        ];
    }

    /** T-GPX-05 */
    public function testSpikeIsRemoved(): void
    {
        $import = $this->validator()->validate(Fixtures::read('gpx/spike.gpx'));

        self::assertSame(1, $import->removedOutliers);
        self::assertCount(300, $import->points);
        self::assertEqualsWithDelta(3000.0, $import->lengthM, 5.0);
        self::assertStringContainsString('1 GPS-Ausreißer', $import->warnings[0]);
        self::assertCount(2, $import->simplified);
    }

    /** T-GPX-06 */
    public function testLoopDetection(): void
    {
        self::assertTrue($this->validator()->validate(Fixtures::read('gpx/loop_10km.gpx'))->isLoop);
        self::assertFalse($this->validator()->validate(Fixtures::read('gpx/simple_line.gpx'))->isLoop);
        $nearLoop = $this->validator(new GpxLimits(loopToleranceM: 5000.0))->validate(Fixtures::read('gpx/simple_line.gpx'));
        self::assertTrue($nearLoop->isLoop, 'the tolerance comes from gpx.loop_tolerance_m');
    }

    /** T-GPX-07 */
    public function testWriterParserRoundtrip(): void
    {
        $points = GeoFactory::dense([[0, 0], [1500, 400], [3000, 0]], 20.0);

        $xml = GpxWriter::write($points, 'Test <Route> & "Name"');
        $parsed = (new GpxParser())->parse($xml);

        $roundtrip = $parsed->points();
        self::assertCount(count($points), $roundtrip);
        foreach ($points as $i => $point) {
            self::assertEqualsWithDelta($point->lat, $roundtrip[$i]->lat, 5e-7);
            self::assertEqualsWithDelta($point->lon, $roundtrip[$i]->lon, 5e-7);
        }

        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $root = $dom->documentElement;
        self::assertNotNull($root);
        self::assertSame('gpx', $root->localName);
        self::assertSame('1.1', $root->getAttribute('version'));
        self::assertSame(GpxWriter::NAMESPACE_URI, $root->namespaceURI);
        self::assertSame('Test <Route> & "Name"', $dom->getElementsByTagName('name')->item(0)?->textContent);
        self::assertSame(1, $dom->getElementsByTagName('trk')->length);
        self::assertMatchesRegularExpression('/lat="\d+\.\d{6}" lon="\d+\.\d{6}"/', $xml);
    }

    public function testWriterStripsInvalidXmlCharacters(): void
    {
        $xml = GpxWriter::write(GeoFactory::line(100.0, 50.0), "Name\x01mit\x0BSteuerzeichen");

        self::assertTrue((new \DOMDocument())->loadXML($xml));
        self::assertStringContainsString('Namemit' . 'Steuerzeichen', $xml);
    }

    public function testSimplifiedGeometryStaysWithinTolerance(): void
    {
        $import = $this->validator()->validate(Fixtures::read('gpx/hairpins.gpx'));

        self::assertLessThan(count($import->points), count($import->simplified));
        self::assertEqualsWithDelta(Haversine::length($import->points), Haversine::length($import->simplified), 150.0);
    }
}
