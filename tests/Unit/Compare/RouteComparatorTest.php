<?php

declare(strict_types=1);

namespace App\Tests\Unit\Compare;

use App\Compare\CompareConfig;
use App\Compare\Deviation;
use App\Compare\RouteComparator;
use App\Compare\RouteLine;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Resampler;
use App\Geo\Track;
use App\Routing\WaySegment;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\TestCase;

/**
 * T-CMP-01 ... T-CMP-18 with synthetic geometries (SPECIFICATION section 6).
 */
final class RouteComparatorTest extends TestCase
{
    private CompareConfig $config;

    protected function setUp(): void
    {
        $this->config = new CompareConfig();
    }

    /** @return list<Deviation> */
    private function compare(RouteLine $reference, RouteLine $current): array
    {
        return RouteComparator::compare($reference, $current, $this->config);
    }

    /** @return list<LatLon> */
    private static function straight(float $length): array
    {
        return CompareFactory::path([[0, 0], [$length, 0]]);
    }

    public function testCmp01IdenticalLinesWithDifferentDensityHaveNoDeviation(): void
    {
        $dense = CompareFactory::path([[0, 0], [3000, 0]], 1.0);
        $sparse = GeoFactory::fromMetres(array_map(static fn (int $i): array => [$i * 200, 0], range(0, 15)));
        $waypoints = CompareFactory::points(0, 1500, 3000);

        self::assertSame([], $this->compare(CompareFactory::line($dense, $waypoints), CompareFactory::line($sparse, $waypoints)));
    }

    public function testCmp02ParallelShiftOf10MetresIsIgnored(): void
    {
        $waypoints = CompareFactory::points(0, 4000);
        $reference = CompareFactory::line(self::straight(4000), $waypoints);
        $current = CompareFactory::line(CompareFactory::path([[0, 0], [950, 0], [1000, 10], [3000, 10], [3050, 0], [4000, 0]]), $waypoints);

        self::assertSame([], $this->compare($reference, $current));
    }

    public function testCmp03ParallelShiftOf40MetresIsMinorGeometryShift(): void
    {
        $waypoints = CompareFactory::points(0, 3000);
        $reference = CompareFactory::line(self::straight(3000), $waypoints);
        $current = CompareFactory::line(CompareFactory::path([[0, 0], [1000, 0], [1100, 40], [1600, 40], [1700, 0], [3000, 0]]), $waypoints);

        $deviations = $this->compare($reference, $current);

        self::assertCount(1, $deviations);
        self::assertSame('geometry_shift', $deviations[0]->kind);
        self::assertSame('minor', $deviations[0]->severity);
        self::assertEqualsWithDelta(40.0, $deviations[0]->maxDistanceM, 2.0);
        self::assertStringStartsWith('Geometrieverschiebung km 1,0', $deviations[0]->title);
    }

    /** @return list<LatLon> 300 m village bypass: max. 120 m away, 150 m longer */
    private static function bypass(): array
    {
        return CompareFactory::path([[0, 0], [1000, 0], [1058.5, 120], [1241.5, 120], [1300, 0], [3000, 0]]);
    }

    public function testCmp04ShortDetourHasCorrectKmRange(): void
    {
        $waypoints = CompareFactory::points(0, 3000);
        $deviations = $this->compare(CompareFactory::line(self::straight(3000), $waypoints), CompareFactory::line(self::bypass(), $waypoints));

        self::assertCount(1, $deviations);
        $d = $deviations[0];
        self::assertSame('detour', $d->kind);
        self::assertEqualsWithDelta(1000.0, $d->refFromM, 20.0);
        self::assertEqualsWithDelta(1300.0, $d->refToM, 20.0);
        self::assertEqualsWithDelta(150.0, $d->deltaLengthM(), 25.0);
        self::assertEqualsWithDelta(120.0, $d->maxDistanceM, 3.0);
        self::assertSame('minor', $d->severity);
    }

    public function testCmp05LongDetourIsMajor(): void
    {
        $waypoints = CompareFactory::points(0, 4000);
        $current = CompareFactory::path([[0, 0], [1000, 0], [1000, 1000], [2000, 1000], [2000, 0], [4000, 0]]);
        $deviations = $this->compare(CompareFactory::line(self::straight(4000), $waypoints), CompareFactory::line($current, $waypoints));

        self::assertCount(1, $deviations);
        self::assertSame('detour', $deviations[0]->kind);
        self::assertSame('major', $deviations[0]->severity);
        self::assertEqualsWithDelta(2000.0, $deviations[0]->deltaLengthM(), 40.0);
        self::assertStringContainsString('(+2,0 km)', $deviations[0]->title);
    }

    /** @return list<LatLon> two rectangular detours of 200 m, $gap metres apart */
    private static function twoDetours(float $gap): array
    {
        $b = 1200 + $gap;

        return CompareFactory::path([[0, 0], [1000, 0], [1000, 100], [1200, 100], [1200, 0], [$b, 0], [$b, 100], [$b + 200, 100], [$b + 200, 0], [3000, 0]]);
    }

    public function testCmp06TwoDetoursSixtyMetresApartStaySeparate(): void
    {
        $waypoints = CompareFactory::points(0, 3000);
        $reference = CompareFactory::line(self::straight(3000), $waypoints);

        $separate = $this->compare($reference, CompareFactory::line(self::twoDetours(60), $waypoints));
        self::assertCount(2, $separate);
        self::assertEqualsWithDelta(1000.0, $separate[0]->refFromM, 15.0);
        self::assertEqualsWithDelta(1260.0, $separate[1]->refFromM, 15.0);

        $merged = $this->compare($reference, CompareFactory::line(self::twoDetours(40), $waypoints));
        self::assertCount(1, $merged);
        self::assertEqualsWithDelta(1000.0, $merged[0]->refFromM, 15.0);
        self::assertEqualsWithDelta(1440.0, $merged[0]->refToM, 15.0);
    }

    public function testCmp07DetourAcrossLegBoundaryIsOneDeviation(): void
    {
        $waypoints = CompareFactory::points(0, 2000, 4000);
        $current = CompareFactory::path([[0, 0], [1500, 0], [1500, 200], [2000, 200], [2000, 0], [2000, -200], [2500, -200], [2500, 0], [4000, 0]]);
        $deviations = $this->compare(CompareFactory::line(self::straight(4000), $waypoints), CompareFactory::line($current, $waypoints));

        self::assertCount(1, $deviations);
        self::assertSame('detour', $deviations[0]->kind);
        self::assertEqualsWithDelta(1500.0, $deviations[0]->refFromM, 15.0);
        self::assertEqualsWithDelta(2500.0, $deviations[0]->refToM, 15.0);
    }

    public function testCmp08LoopWithSelfCrossingFindsDetourOnTheRightBranch(): void
    {
        $reference = GeoFactory::figureEight();
        $length = Haversine::length($reference);
        $quarter = $length / 4;
        $current = CompareFactory::bump($reference, $quarter + 100, $quarter + 500, 100.0);
        $waypoints = [$reference[0], $reference[count($reference) - 1]];

        $deviations = $this->compare(CompareFactory::line($reference, $waypoints), CompareFactory::line($current, $waypoints));

        self::assertCount(1, $deviations);
        self::assertSame('detour', $deviations[0]->kind);
        self::assertEqualsWithDelta($quarter + 100, $deviations[0]->refFromM, 30.0);
        self::assertEqualsWithDelta($quarter + 500, $deviations[0]->refToM, 30.0);
    }

    public function testCmp09SkippedSpurCoversTheWholeSpur(): void
    {
        $reference = CompareFactory::path([[0, 0], [1000, 0], [1000, 500], [1000, 0], [2000, 0]]);
        $waypoints = CompareFactory::points(0, 2000);
        $deviations = $this->compare(CompareFactory::line($reference, $waypoints), CompareFactory::line(self::straight(2000), $waypoints));

        self::assertCount(1, $deviations);
        self::assertEqualsWithDelta(1000.0, $deviations[0]->refLengthM(), 60.0);
        self::assertLessThan(30.0, $deviations[0]->curLengthM());
        self::assertEqualsWithDelta(1000.0, $deviations[0]->refFromM, 30.0);
    }

    public function testCmp10InsertedSpurHasZeroLengthReferenceInterval(): void
    {
        $current = CompareFactory::path([[0, 0], [1000, 0], [1000, 500], [1000, 0], [2000, 0]]);
        $waypoints = CompareFactory::points(0, 2000);
        $deviations = $this->compare(CompareFactory::line(self::straight(2000), $waypoints), CompareFactory::line($current, $waypoints));

        self::assertCount(1, $deviations);
        self::assertSame(0.0, $deviations[0]->refLengthM());
        self::assertEqualsWithDelta(1000.0, $deviations[0]->refFromM, 15.0);
        self::assertGreaterThan(900.0, $deviations[0]->curLengthM());
    }

    public function testCmp11HairpinsWithoutChangeHaveNoDeviation(): void
    {
        $reference = GeoFactory::hairpins();
        $current = Resampler::resample($reference, 7.0);
        $waypoints = [$reference[0], $reference[count($reference) - 1]];

        self::assertSame([], $this->compare(CompareFactory::line($reference, $waypoints), CompareFactory::line($current, $waypoints)));
    }

    public function testCmp12ClosedHairpinBranchIsDetected(): void
    {
        $reference = GeoFactory::hairpins();
        $track = new Track($reference);
        $turn = M_PI * 15.0;
        $endBranch2 = 2000 + 3 * 500 + 2 * $turn;
        $endBranch4 = 2000 + 5 * 500 + 4 * $turn;
        $current = [...$track->slice(0, $endBranch2), ...$track->slice($endBranch4, $track->length())];
        $waypoints = [$reference[0], $reference[count($reference) - 1]];

        $deviations = $this->compare(CompareFactory::line($reference, $waypoints), CompareFactory::line($current, $waypoints));

        $detours = array_values(array_filter($deviations, static fn (Deviation $d): bool => $d->kind === 'detour'));
        self::assertNotEmpty($detours);
        $covered = array_sum(array_map(static fn (Deviation $d): float => $d->refLengthM(), $detours));
        self::assertGreaterThan(800.0, $covered);
        self::assertGreaterThanOrEqual($endBranch2 - 100, $detours[0]->refFromM);
        self::assertLessThanOrEqual($endBranch4 + 100, $detours[count($detours) - 1]->refToM);
    }

    public function testCmp13WaypointOnParallelWayIsMajorWaypointShift(): void
    {
        $waypoints = CompareFactory::points(0, 2000, 4000);
        $current = CompareFactory::path([[0, 0], [1880, 0], [1900, 20], [2100, 20], [2120, 0], [4000, 0]]);
        $deviations = $this->compare(CompareFactory::line(self::straight(4000), $waypoints), CompareFactory::line($current, $waypoints));

        self::assertCount(1, $deviations);
        self::assertSame('waypoint_shift', $deviations[0]->kind);
        self::assertSame('major', $deviations[0]->severity);
        self::assertSame(1, $deviations[0]->waypointIndex);
        self::assertEqualsWithDelta(1950.0, $deviations[0]->refFromM, 1.0);
        self::assertEqualsWithDelta(2050.0, $deviations[0]->refToM, 1.0);
        self::assertStringContainsString('punkt 2 verschoben', $deviations[0]->title);
    }

    public function testCmp14UnmatchedWaypointMergesLegsWithoutCrash(): void
    {
        $waypoints = CompareFactory::points(0, 2000, 4000);
        $current = CompareFactory::path([[0, 0], [1800, 0], [1800, 300], [2200, 300], [2200, 0], [4000, 0]]);
        $currentLine = CompareFactory::line($current, $waypoints);
        self::assertFalse($currentLine->snaps[1]->matched);

        $deviations = $this->compare(CompareFactory::line(self::straight(4000), $waypoints), $currentLine);

        $kinds = array_map(static fn (Deviation $d): string => $d->kind, $deviations);
        self::assertContains('waypoint_shift', $kinds);
        self::assertContains('detour', $kinds);
        $shift = $deviations[array_search('waypoint_shift', $kinds, true)];
        self::assertTrue($shift->waypointUnmatched);
        self::assertSame('major', $shift->severity);
        $detour = $deviations[array_search('detour', $kinds, true)];
        self::assertEqualsWithDelta(1800.0, $detour->refFromM, 20.0);
        self::assertEqualsWithDelta(2200.0, $detour->refToM, 20.0);
    }

    public function testCmp15NoiseOfFiveMetresIsIgnored(): void
    {
        $metres = [];
        for ($i = 0; $i <= 400; $i++) {
            $metres[] = [$i * 10.0, 5.0 * sin($i * 1.7)];
        }
        $waypoints = CompareFactory::points(0, 2000, 4000);
        $current = GeoFactory::fromMetres($metres);

        self::assertSame([], $this->compare(CompareFactory::line(self::straight(4000), $waypoints), CompareFactory::line($current, $waypoints)));
    }

    public function testCmp17DetourOverTrackIsMajorAndTitleNamesTheTagChange(): void
    {
        $waypoints = CompareFactory::points(0, 3000);
        $current = self::bypass();
        $length = Haversine::length($current);
        $segments = [
            new WaySegment(0, 1000, CompareFactory::TAGS),
            new WaySegment(1000, 1450, 'highway=track surface=gravel'),
            new WaySegment(1450, $length, CompareFactory::TAGS),
        ];
        $deviations = $this->compare(CompareFactory::line(self::straight(3000), $waypoints), CompareFactory::line($current, $waypoints, $segments));

        self::assertCount(1, $deviations);
        self::assertSame('detour', $deviations[0]->kind);
        self::assertSame('major', $deviations[0]->severity);
        self::assertSame('highway=track surface=gravel', $deviations[0]->curWaytags[0]);
        self::assertStringContainsString('größter Anteil bisher secondary, jetzt track', $deviations[0]->title);
        self::assertStringStartsWith('Umleitung km 1,0', $deviations[0]->title);
        self::assertStringContainsString('(+', $deviations[0]->title);
    }

    public function testDeviationPartsIncludeContextAndBufferedBox(): void
    {
        $waypoints = CompareFactory::points(0, 3000);
        $deviations = $this->compare(CompareFactory::line(self::straight(3000), $waypoints), CompareFactory::line(self::bypass(), $waypoints));
        $d = $deviations[0];

        $refPart = Polyline::decode($d->refPart);
        self::assertEqualsWithDelta($d->refLengthM() + 200, Haversine::length($refPart), 2.0);
        self::assertNotSame('', $d->curPart);
        foreach ([...$refPart, ...Polyline::decode($d->curPart)] as $point) {
            self::assertTrue($d->bbox->contains($point));
        }
        self::assertSame([CompareFactory::TAGS], $d->refWaytags);
    }

    public function testCmp19SixtyMetreSpurOnFiveKilometresIsReported(): void
    {
        $waypoints = CompareFactory::points(0, 5000);
        $reference = CompareFactory::line(CompareFactory::path([[0, 0], [5000, 0]]), $waypoints);
        $currentLine = CompareFactory::line(
            CompareFactory::path([[0, 0], [2500, 0], [2500, 30], [2500, 0], [5000, 0]]),
            $waypoints,
        );
        $deviations = RouteComparator::compare($reference, $currentLine, new CompareConfig());

        self::assertGreaterThan(55.0, $currentLine->length() - $reference->length());
        self::assertNotEmpty($deviations);
        self::assertGreaterThan(55.0, $deviations[0]->deltaLengthM());
    }

    public function testCmp20DoubleLoopVersusSingleLoopIsReported(): void
    {
        $loop = CompareFactory::path([[0, 0], [2000, 0], [2000, 1000], [0, 1000], [0, 0]]);
        $track = new Track($loop);
        $length = $track->length();
        $single = $loop;
        $double = [...$track->slice(0, $length), ...$track->slice(0, $length)];
        $waypoints = [$loop[0], $loop[array_key_last($loop)]];
        $reference = CompareFactory::line($single, $waypoints);
        $current = CompareFactory::line($double, $waypoints);
        $deviations = $this->compare($reference, $current);

        self::assertNotEmpty($deviations);
        $totalExtra = array_sum(array_map(static fn (Deviation $d): float => max(0.0, $d->deltaLengthM()), $deviations));
        self::assertGreaterThan(3000.0, $totalExtra);
    }

    public function testCmp21UnchangedFiveKilometreRouteHasNoDeviation(): void
    {
        $waypoints = CompareFactory::points(0, 2500, 5000);
        $line = CompareFactory::line(self::straight(5000), $waypoints);

        self::assertSame([], $this->compare($line, $line));
    }

    public function testCmp22SmallGpsJitterOnFiveKilometresIsIgnored(): void
    {
        $metres = [];
        for ($i = 0; $i <= 500; $i++) {
            $metres[] = [$i * 10.0, 4.0 * sin($i * 1.4)];
        }
        $waypoints = CompareFactory::points(0, 5000);
        $reference = CompareFactory::line(self::straight(5000), $waypoints);
        $current = CompareFactory::line(GeoFactory::fromMetres($metres), $waypoints);

        self::assertSame([], $this->compare($reference, $current));
    }

    public function testCmp18LongRouteIsFastAndSmall(): void
    {
        $metres = [];
        for ($x = 0; $x <= 312000; $x += 200) {
            $metres[] = [$x, 800.0 * sin($x / 9000.0)];
        }
        $reference = GeoFactory::dense($metres, 10.0);
        $current = CompareFactory::bump($reference, 150000, 151000, 200.0);
        $length = Haversine::length($reference);
        $positions = [];
        for ($s = 0.0; $s < $length - 1000; $s += 5000.0) {
            $positions[] = $s;
        }
        $positions[] = $length;
        $waypoints = CompareFactory::atPositions($reference, ...$positions);
        $referenceLine = CompareFactory::line($reference, $waypoints);
        $currentLine = CompareFactory::line($current, $waypoints);

        gc_collect_cycles();
        $memoryBefore = memory_get_usage();
        $start = hrtime(true);
        $deviations = $this->compare($referenceLine, $currentLine);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertCount(1, $deviations);
        self::assertLessThan(3.0, $seconds, sprintf('comparison took %.2f s', $seconds));
        self::assertLessThan(128 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore + memory_get_usage());
    }
}
