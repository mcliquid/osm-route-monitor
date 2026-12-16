<?php

declare(strict_types=1);

namespace App\Tests\Unit\Geo;

use App\Geo\BoundingBox;
use App\Geo\GeoMath;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\Resampler;
use App\Geo\SegmentIndex;
use App\Geo\Simplifier;
use App\Geo\Track;
use App\Geo\TrackCleaner;
use App\Geo\Xy;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\TestCase;

final class GeoTest extends TestCase
{
    /** T-GEO-01 */
    public function testHaversinePalmaSoller(): void
    {
        // Reference computed independently with the spherical law of cosines (R = 6 371 008.8 m).
        $distance = Haversine::distance(new LatLon(39.5696, 2.6502), new LatLon(39.7662, 2.7154));

        self::assertEqualsWithDelta(22562.029, $distance, 22562.029 * 0.001);
        self::assertEqualsWithDelta(111195.08, Haversine::distance(new LatLon(0, 0), new LatLon(1, 0)), 0.01);
        self::assertSame(0.0, Haversine::distance(new LatLon(10, 10), new LatLon(10, 10)));
    }

    /** T-GEO-02 */
    public function testPolylineRoundtripPrecisionSix(): void
    {
        mt_srand(1234);
        $points = [];
        for ($i = 0; $i < 10000; $i++) {
            $points[] = new LatLon(mt_rand(-89000000, 89000000) / 1000000 + mt_rand(0, 999) / 1000000000, mt_rand(-179000000, 179000000) / 1000000);
        }

        $decoded = Polyline::decode(Polyline::encode($points));

        self::assertCount(10000, $decoded);
        foreach ($points as $i => $point) {
            self::assertEqualsWithDelta($point->lat, $decoded[$i]->lat, 1e-6);
            self::assertEqualsWithDelta($point->lon, $decoded[$i]->lon, 1e-6);
        }
    }

    public function testPolylineKnownValueAndMalformedInput(): void
    {
        $points = [new LatLon(38.5, -120.2), new LatLon(40.7, -120.95), new LatLon(43.252, -126.453)];
        $decoded = Polyline::decode(Polyline::encode($points));
        self::assertEqualsWithDelta(43.252, $decoded[2]->lat, 1e-9);
        self::assertSame([], Polyline::decode(''));

        $this->expectException(\InvalidArgumentException::class);
        Polyline::decode('_p~iF~ps|U_');
    }

    /** T-GEO-03 */
    public function testResamplerLine1003Metres(): void
    {
        $line = GeoFactory::fromMetres([[0, 0], [1003, 0]]);
        $length = Haversine::length($line);

        $resampled = Resampler::resample($line, 10.0);

        self::assertCount(102, $resampled, '101 samples at 0..1000 m plus the end point');
        self::assertSame($line[0], $resampled[0]);
        self::assertSame($line[1], $resampled[101]);
        for ($i = 1; $i <= 100; $i++) {
            self::assertEqualsWithDelta(10.0, Haversine::distance($resampled[$i - 1], $resampled[$i]), 0.01);
        }
        self::assertEqualsWithDelta($length, Haversine::length($resampled), 0.01);
    }

    /** T-GEO-04 */
    public function testResamplerIsIndependentOfInputDensity(): void
    {
        $sparse = GeoFactory::fromMetres([[0, 0], [500, 3], [1000, 6], [1500, 9]]);
        $denseMetres = [];
        for ($x = 0; $x <= 1500; $x++) {
            $denseMetres[] = [$x, $x * 0.006];
        }
        $dense = GeoFactory::fromMetres($denseMetres);

        $a = Resampler::resample($sparse, 10.0);
        $b = Resampler::resample($dense, 10.0);

        self::assertCount(count($a), $b);
        foreach ($a as $i => $point) {
            self::assertLessThan(0.5, Haversine::distance($point, $b[$i]));
        }
    }

    public function testResamplerEdgeCases(): void
    {
        $one = [new LatLon(1, 1)];
        self::assertSame($one, Resampler::resample($one, 10.0));
        $same = [new LatLon(1, 1), new LatLon(1, 1)];
        self::assertCount(2, Resampler::resample($same, 10.0));
        $exact = GeoFactory::fromMetres([[0, 0], [1000, 0]]);
        self::assertCount(101, Resampler::resample($exact, 10.0), 'an exact multiple does not duplicate the end point');
        $this->expectException(\InvalidArgumentException::class);
        Resampler::resample($exact, 0.0);
    }

    /** T-GEO-05 */
    public function testProjectionDistanceMatchesHaversineAt39Point5Degrees(): void
    {
        $projection = new Projection(new LatLon(39.5, 2.9));
        $a = new LatLon(39.5, 2.9);
        $b = new LatLon(39.504, 2.909);
        $p = new LatLon(39.5035, 2.9075);

        $pa = $projection->toXy($a);
        $pb = $projection->toXy($b);
        $pp = $projection->toXy($p);
        $result = GeoMath::pointSegment($pp, $pa, $pb);

        $foot = $projection->toLatLon($result->foot);
        $expected = Haversine::distance($p, $foot);
        self::assertGreaterThan(10.0, $result->distance);
        self::assertEqualsWithDelta($expected, $result->distance, $expected * 0.005);
        self::assertEqualsWithDelta(Haversine::distance($a, $b), GeoMath::distance($pa, $pb), Haversine::distance($a, $b) * 0.005);

        $roundtrip = $projection->toLatLon($projection->toXy($p));
        self::assertEqualsWithDelta($p->lat, $roundtrip->lat, 1e-12);
        self::assertEqualsWithDelta($p->lon, $roundtrip->lon, 1e-12);
    }

    public function testPointSegmentClampsToEndpointsAndHandlesDegenerateSegment(): void
    {
        $a = new Xy(0, 0);
        $b = new Xy(10, 0);
        self::assertEqualsWithDelta(5.0, GeoMath::pointSegment(new Xy(-3, 4), $a, $b)->distance, 1e-9);
        self::assertSame(1.0, GeoMath::pointSegment(new Xy(20, 0), $a, $b)->t);
        self::assertEqualsWithDelta(5.0, GeoMath::pointSegment(new Xy(3, 4), $a, $a)->distance, 1e-9);
    }

    public function testTurnAngle(): void
    {
        self::assertEqualsWithDelta(0.0, GeoMath::turnAngleDeg(new Xy(0, 0), new Xy(1, 0), new Xy(2, 0)), 1e-9);
        self::assertEqualsWithDelta(90.0, GeoMath::turnAngleDeg(new Xy(0, 0), new Xy(1, 0), new Xy(1, 1)), 1e-9);
        self::assertEqualsWithDelta(90.0, GeoMath::turnAngleDeg(new Xy(0, 0), new Xy(1, 0), new Xy(1, -1)), 1e-9);
        self::assertEqualsWithDelta(180.0, GeoMath::turnAngleDeg(new Xy(0, 0), new Xy(1, 0), new Xy(0, 0)), 1e-9);
        self::assertSame(0.0, GeoMath::turnAngleDeg(new Xy(0, 0), new Xy(0, 0), new Xy(1, 1)));
    }

    /** T-GEO-06 */
    public function testSegmentIndexMatchesBruteForce(): void
    {
        mt_srand(99);
        $points = [];
        $x = 0.0;
        $y = 0.0;
        for ($i = 0; $i < 600; $i++) {
            $x += mt_rand(-400, 600) / 10;
            $y += mt_rand(-500, 500) / 10;
            $points[] = new Xy($x, $y);
        }
        $index = new SegmentIndex($points, 50.0);
        $segments = $index->segmentCount();

        for ($q = 0; $q < 150; $q++) {
            $p = new Xy(mt_rand(-500, 3000) / 1.0, mt_rand(-1500, 1500) / 1.0);
            $radius = [15.0, 40.0, 60.0, 130.0][$q % 4];

            $expected = [];
            for ($s = 0; $s < $segments; $s++) {
                if (GeoMath::pointSegment($p, $points[$s], $points[$s + 1])->distance <= $radius) {
                    $expected[] = $s;
                }
            }
            $actual = array_map(static fn ($hit): int => $hit->segment, $index->within($p, $radius));

            self::assertSame($expected, $actual, "query {$q}");
        }
    }

    public function testSegmentIndexAlongAndNearest(): void
    {
        $index = new SegmentIndex([new Xy(0, 0), new Xy(100, 0), new Xy(100, 100)]);
        $hits = $index->within(new Xy(100, 40), 10.0);

        self::assertCount(1, $hits);
        self::assertSame(1, $hits[0]->segment);
        self::assertEqualsWithDelta(140.0, $hits[0]->along, 1e-9);
        self::assertEqualsWithDelta(200.0, $index->totalLength(), 1e-9);
        $nearest = $index->nearestBruteForce(new Xy(-30, 0));
        self::assertNotNull($nearest);
        self::assertSame(0, $nearest->segment);
        self::assertEqualsWithDelta(30.0, $nearest->distance, 1e-9);
    }

    public function testTrackPositionsAndSlice(): void
    {
        $track = new Track(GeoFactory::line(1000.0, 100.0));

        self::assertEqualsWithDelta(1000.0, $track->length(), 0.01);
        self::assertSame(11, $track->count());
        $mid = $track->pointAt(450.0);
        self::assertEqualsWithDelta(450.0, Haversine::distance($track->points[0], $mid), 0.01);
        self::assertSame($track->points[0], $track->pointAt(-5.0));
        self::assertSame($track->points[10], $track->pointAt(5000.0));
        self::assertSame(4, $track->segmentAt(450.0));

        $slice = $track->slice(150.0, 350.0);
        self::assertCount(4, $slice);
        self::assertEqualsWithDelta(200.0, Haversine::length($slice), 0.01);
    }

    public function testBoundingBoxJsonAndBuffer(): void
    {
        $box = BoundingBox::fromPoints([new LatLon(39.5, 2.5), new LatLon(39.9, 3.0)]);

        self::assertSame('[2.5,39.5,3,39.9]', $box->toJson());
        $again = BoundingBox::fromJson($box->toJson());
        self::assertSame($box->minLat, $again->minLat);
        self::assertSame($box->maxLon, $again->maxLon);
        $buffered = $box->buffered(1000.0);
        self::assertEqualsWithDelta(39.5 - 0.00899, $buffered->minLat, 0.0001);
        self::assertTrue($buffered->contains(new LatLon(39.499, 2.5)));
        self::assertFalse($box->contains(new LatLon(39.499, 2.5)));
    }

    public function testTrackCleanerRemovesDuplicatesAndSpikes(): void
    {
        $points = GeoFactory::line(1000.0, 10.0);
        $withDuplicate = [$points[0], $points[0], ...array_slice($points, 1)];
        $cleaned = TrackCleaner::clean($withDuplicate);
        self::assertSame(1, $cleaned['removed_duplicates']);
        self::assertCount(count($points), $cleaned['points']);

        $spiked = GeoFactory::spike();
        $result = TrackCleaner::clean($spiked);
        self::assertSame(1, $result['removed_outliers']);
        self::assertEqualsWithDelta(3000.0, Haversine::length($result['points']), 1.0);
    }

    public function testSimplifierKeepsEndpointsAndShape(): void
    {
        $line = GeoFactory::line(2000.0, 10.0);
        $simplified = Simplifier::douglasPeucker($line, 2.0);
        self::assertCount(2, $simplified);
        self::assertSame($line[0], $simplified[0]);

        $corner = GeoFactory::dense([[0, 0], [500, 0], [500, 500]], 10.0);
        $simplifiedCorner = Simplifier::douglasPeucker($corner, 2.0);
        self::assertCount(3, $simplifiedCorner);
        self::assertSame([], Simplifier::douglasPeucker([], 2.0));
    }
}
