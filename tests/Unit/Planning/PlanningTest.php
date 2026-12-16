<?php

declare(strict_types=1);

namespace App\Tests\Unit\Planning;

use App\Geo\GeoMath;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Projection;
use App\Geo\SegmentIndex;
use App\Geo\Track;
use App\Geo\Xy;
use App\Gpx\GpxLimits;
use App\Gpx\GpxValidator;
use App\Planning\AssembledRoute;
use App\Planning\Chunk;
use App\Planning\ChunkConfig;
use App\Planning\ChunkPlanner;
use App\Planning\PlannerConfig;
use App\Planning\ReferenceBuilder;
use App\Planning\Waypoint;
use App\Planning\WaypointPlan;
use App\Planning\WaypointPlanner;
use App\Routing\FakeRoutingProvider;
use App\Routing\RoutingRequest;
use App\Routing\RoutingResult;
use App\Routing\WaySegment;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\TestConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * T-PLAN-01..12: WaypointPlanner, ChunkPlanner and ReferenceBuilder with synthetic tracks and GPX fixtures.
 */
final class PlanningTest extends TestCase
{
    private PlannerConfig $planner;
    private ChunkConfig $chunking;

    protected function setUp(): void
    {
        $config = TestConfig::create();
        $this->planner = PlannerConfig::fromConfig($config);
        $this->chunking = ChunkConfig::fromConfig($config);
    }

    /** @param list<LatLon> $points */
    private function prepared(array $points): Track
    {
        return WaypointPlanner::prepare($points, $this->planner);
    }

    private function fixtureTrack(string $name): Track
    {
        $import = (new GpxValidator(new GpxLimits()))->validate(Fixtures::read('gpx/' . $name));

        return $this->prepared($import->points);
    }

    /** A gently curving line of the given length (no unsafe zones). */
    private function gentleTrack(float $lengthM): Track
    {
        $metres = [];
        for ($x = 0.0; $x <= $lengthM; $x += 500.0) {
            $metres[] = [$x, 300.0 * sin($x / 20000.0)];
        }

        return $this->prepared(GeoFactory::dense($metres, 10.0));
    }

    private function turnAt(Track $track, float $position): float
    {
        $projection = Projection::forPoints($track->points);
        $w = $this->planner->turnWindowM;

        return GeoMath::turnAngleDeg(
            $projection->toXy($track->pointAt(max(0.0, $position - $w))),
            $projection->toXy($track->pointAt($position)),
            $projection->toXy($track->pointAt(min($track->length(), $position + $w))),
        );
    }

    /** @return list<Waypoint> */
    private function inner(WaypointPlan $plan): array
    {
        return array_slice($plan->waypoints, 1, -1);
    }

    /** T-PLAN-01 */
    public function testLongRouteGetsEvenlySpacedWaypointsWithLockedEnds(): void
    {
        $track = $this->gentleTrack(312000.0);
        $plan = WaypointPlanner::plan($track, $this->planner);

        self::assertCount(64, $plan->waypoints, '62 intermediate points + 2 fixed points');
        self::assertTrue($plan->waypoints[0]->locked);
        self::assertTrue($plan->waypoints[63]->locked);
        self::assertSame(0.0, $plan->waypoints[0]->gpxPosM);
        self::assertEqualsWithDelta($track->length(), $plan->waypoints[63]->gpxPosM, 1e-6);
        foreach ($this->inner($plan) as $waypoint) {
            self::assertFalse($waypoint->locked);
            self::assertFalse($waypoint->risky);
            self::assertNull($waypoint->refPosM);
        }
        $sum = 0.0;
        for ($i = 1; $i < 64; $i++) {
            $gap = $plan->waypoints[$i]->gpxPosM - $plan->waypoints[$i - 1]->gpxPosM;
            $sum += $gap;
            self::assertGreaterThanOrEqual(1500.0, $gap);
            self::assertLessThanOrEqual(6000.0, $gap);
        }
        self::assertEqualsWithDelta($track->length() / 63, $sum / 63, 1.0, 'mean spacing about 4.95 km');
    }

    /** T-PLAN-02 */
    public function testNoWaypointNearTheCrossingOfAFigureEight(): void
    {
        $track = $this->fixtureTrack('figure_eight.gpx');
        $crossing = GeoFactory::projection()->toLatLon(new Xy(0.0, 0.0));
        $plan = WaypointPlanner::plan($track, $this->planner);

        self::assertGreaterThan(2, $plan->count());
        foreach ($plan->waypoints as $waypoint) {
            if ($waypoint->locked) {
                continue;
            }
            self::assertGreaterThanOrEqual(100.0, Haversine::distance($waypoint->point, $crossing), 'waypoint at ' . $waypoint->gpxPosM);
        }
    }

    /** T-PLAN-03 */
    public function testOutAndBackRoutesNeverGetSafeLookingPointsOnTheDoubledPart(): void
    {
        $track = $this->fixtureTrack('out_and_back.gpx');
        $plan = WaypointPlanner::plan($track, $this->planner);

        self::assertNotEmpty($this->inner($plan));
        foreach ($this->inner($plan) as $waypoint) {
            self::assertTrue($waypoint->risky, 'every position of a pure out-and-back is unsafe, so the point is marked risky');
        }
    }

    public function testOnlyTheDoubledPartOfAPartialOutAndBackIsUnsafe(): void
    {
        // 0 -> 10 km east, then back to 5 km: [5 km, 10 km] is driven twice.
        $track = $this->prepared(GeoFactory::dense([[0, 0], [10000, 0], [5000, 0]]));
        $zones = WaypointPlanner::unsafeZones($track, $this->planner);

        self::assertCount(1, $zones);
        self::assertEqualsWithDelta(4860.0, $zones[0][0], 20.0, 'doubled part starts at 5 km - 40 m proximity - 100 m buffer');
        self::assertEqualsWithDelta($track->length(), $zones[0][1], 150.0);

        $plan = WaypointPlanner::plan($track, $this->planner);
        $inner = $this->inner($plan);
        self::assertCount(2, $inner);
        self::assertFalse($inner[0]->risky);
        self::assertLessThan(4860.0, $inner[0]->gpxPosM, 'moved in front of the doubled part');
        self::assertTrue($inner[1]->risky);
    }

    /** T-PLAN-04 */
    public function testHairpinsGetNoWaypointsInSharpTurns(): void
    {
        $track = $this->fixtureTrack('hairpins.gpx');
        $plan = WaypointPlanner::plan($track, $this->planner);

        foreach ($this->inner($plan) as $waypoint) {
            self::assertTrue(
                $waypoint->risky || $this->turnAt($track, $waypoint->gpxPosM) <= 35.0,
                'waypoint at ' . $waypoint->gpxPosM . ' m sits in a curve',
            );
        }
    }

    public function testSharpTurnsAloneMakeTheirSurroundingsUnsafe(): void
    {
        // Switchbacks with legs 120 m apart (no self proximity) and semicircles of radius 60 m: only the direction
        // change makes the bends unsafe.
        $metres = [];
        for ($i = 0; $i < 4; $i++) {
            $east = $i % 2 === 0;
            $y = 120.0 * $i;
            $metres[] = [$east ? 0 : 3000, $y];
            $metres[] = [$east ? 3000 : 0, $y];
            if ($i < 3) {
                for ($k = 1; $k <= 30; $k++) {
                    $angle = M_PI * $k / 30;
                    $dx = 60.0 * sin($angle);
                    $metres[] = [$east ? 3000 + $dx : -$dx, $y + 60.0 - 60.0 * cos($angle)];
                }
            }
        }
        $track = $this->prepared(GeoFactory::dense($metres));
        $zones = WaypointPlanner::unsafeZones($track, $this->planner);

        self::assertNotEmpty($zones);
        $plan = WaypointPlanner::plan($track, $this->planner);
        foreach ($this->inner($plan) as $waypoint) {
            self::assertTrue($waypoint->risky || $this->turnAt($track, $waypoint->gpxPosM) <= 35.0);
        }
        foreach ($zones as $zone) {
            self::assertLessThan($zone[1], $zone[0]);
        }
    }

    /** T-PLAN-05 */
    public function testLoopKeepsStartAndEndEvenWhenTheyTouch(): void
    {
        $track = $this->fixtureTrack('loop_10km.gpx');
        $plan = WaypointPlanner::plan($track, $this->planner);

        self::assertGreaterThanOrEqual(3, $plan->count());
        self::assertTrue($plan->waypoints[0]->locked);
        self::assertTrue($plan->waypoints[$plan->count() - 1]->locked);
        self::assertLessThan(5.0, Haversine::distance($plan->waypoints[0]->point, $plan->waypoints[$plan->count() - 1]->point));
        foreach ($this->inner($plan) as $waypoint) {
            self::assertFalse($waypoint->risky, 'the far side of the loop is safe');
        }
    }

    public function testAlmostClosedLoopKeepsBothEnds(): void
    {
        $loop = GeoFactory::loop(10000.0);
        $track = new Track($loop);
        $almost = $track->slice(0.0, 10000.0 - 150.0); // ends about 150 m before the start
        $prepared = $this->prepared($almost);
        $plan = WaypointPlanner::plan($prepared, $this->planner);

        self::assertLessThan(300.0, Haversine::distance($almost[0], $almost[count($almost) - 1]));
        self::assertSame(0.0, $plan->waypoints[0]->gpxPosM);
        self::assertEqualsWithDelta($prepared->length(), $plan->waypoints[$plan->count() - 1]->gpxPosM, 1e-6);
        self::assertGreaterThanOrEqual(3, $plan->count());
    }

    /** T-PLAN-06 */
    public function testShortRouteHasOnlyStartAndEnd(): void
    {
        $plan = WaypointPlanner::plan($this->fixtureTrack('simple_line.gpx'), $this->planner);

        self::assertCount(2, $plan->waypoints);
        self::assertTrue($plan->waypoints[0]->locked && $plan->waypoints[1]->locked);
    }

    public function testPointsTooCloseToTheEndAreDropped(): void
    {
        // 5.8 km: n = 2, the single intermediate point (2.9 km) is fine; at 5.0 km + 1 m it would be dropped.
        $plan = WaypointPlanner::plan($this->gentleTrack(5800.0), $this->planner);
        self::assertCount(3, $plan->waypoints);

        $tight = new PlannerConfig(waypointSpacingM: 1000.0, minSpacingM: 1500.0);
        $dense = WaypointPlanner::plan($this->gentleTrack(3000.0), $tight);
        for ($i = 1; $i < $dense->count(); $i++) {
            self::assertGreaterThanOrEqual(1500.0, $dense->waypoints[$i]->gpxPosM - $dense->waypoints[$i - 1]->gpxPosM);
        }
        self::assertTrue($dense->waypoints[0]->locked && $dense->waypoints[$dense->count() - 1]->locked);
    }

    /** T-PLAN-07 */
    public function testChunksForA312KmRoute(): void
    {
        $plan = WaypointPlanner::plan($this->gentleTrack(312000.0), $this->planner);
        $chunks = ChunkPlanner::chunks($plan, $this->chunking);

        self::assertCount(7, $chunks);
        self::assertSame(0, $chunks[0]->startIndex);
        self::assertSame(63, $chunks[6]->endIndex);
        foreach ($chunks as $i => $chunk) {
            self::assertSame($i, $chunk->index);
            self::assertLessThanOrEqual(15, $chunk->pointCount());
            self::assertLessThanOrEqual(50000.0, $chunk->gpxLengthM);
            self::assertFalse($chunk->oversized);
            if ($i > 0) {
                self::assertSame($chunks[$i - 1]->endIndex, $chunk->startIndex, 'neighbours share their boundary point');
            }
        }
        self::assertSame([], ChunkPlanner::warnings($chunks));
    }

    public function testChunksRespectThePointLimitForShortLegs(): void
    {
        $waypoints = [];
        for ($i = 0; $i < 40; $i++) {
            $waypoints[] = new Waypoint(new LatLon(39.5, 2.5 + $i * 0.01), $i * 1000.0);
        }
        $chunks = ChunkPlanner::chunks(new WaypointPlan($waypoints), $this->chunking);

        self::assertCount(3, $chunks);
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(15, $chunk->pointCount());
        }
        self::assertSame(39, $chunks[2]->endIndex);
        self::assertSame(
            [$waypoints[0]->point, $waypoints[1]->point],
            array_slice(ChunkPlanner::points($chunks[0], new WaypointPlan($waypoints)), 0, 2),
        );
    }

    /** T-PLAN-08 */
    public function testLegLongerThanTheLimitGetsItsOwnChunkAndAWarning(): void
    {
        $positions = [0.0, 60000.0, 65000.0, 70000.0];
        $waypoints = [];
        foreach ($positions as $i => $position) {
            $waypoints[] = new Waypoint(new LatLon(39.5, 2.5 + $i * 0.1), $position);
        }
        $chunks = ChunkPlanner::chunks(new WaypointPlan($waypoints), $this->chunking);

        self::assertCount(2, $chunks);
        self::assertTrue($chunks[0]->oversized);
        self::assertSame([0, 1], [$chunks[0]->startIndex, $chunks[0]->endIndex]);
        self::assertFalse($chunks[1]->oversized);
        self::assertSame([1, 3], [$chunks[1]->startIndex, $chunks[1]->endIndex]);

        $warnings = ChunkPlanner::warnings($chunks);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('60,0 km', $warnings[0]);
    }

    public function testChunkSerialisationRoundTrips(): void
    {
        $chunk = new Chunk(2, 10, 20, 49123.5, true);
        self::assertEquals($chunk, Chunk::fromArray($chunk->toArray()));

        $plan = new WaypointPlan([
            new Waypoint(new LatLon(39.5, 2.5), 0.0, 0.0, true),
            new Waypoint(new LatLon(39.6, 2.6), 123.45, 130.0, false, true, true),
        ]);
        $again = WaypointPlan::fromJson($plan->toJson());
        self::assertEquals(
            array_map(static fn (Waypoint $w): array => $w->toArray(), $plan->waypoints),
            array_map(static fn (Waypoint $w): array => $w->toArray(), $again->waypoints),
        );
        $this->expectException(InvalidArgumentException::class);
        new WaypointPlan([$plan->waypoints[0]]);
    }

    /**
     * Routes every chunk with the fake provider and assembles the result.
     *
     * @return array{0:AssembledRoute,1:list<Chunk>}
     */
    private function route(FakeRoutingProvider $provider, WaypointPlan $plan): array
    {
        $chunks = ChunkPlanner::chunks($plan, $this->chunking);
        $results = [];
        foreach ($chunks as $chunk) {
            $results[] = $provider->route(new RoutingRequest(ChunkPlanner::points($chunk, $plan), 'fastbike'));
        }

        return [ReferenceBuilder::assemble($results, $plan, $chunks), $chunks];
    }

    /** @return list<LatLon> a detour: sideways by $offsetM between two base positions */
    private function sidewaysDetour(Track $base, float $from, float $to, float $offsetM): array
    {
        $projection = Projection::forPoints($base->points);
        $points = [];
        foreach ([[$from, 0.0], [$from + ($to - $from) * 0.25, $offsetM], [$from + ($to - $from) * 0.75, $offsetM], [$to, 0.0]] as [$position, $offset]) {
            $xy = $projection->toXy($base->pointAt($position));
            $points[] = $projection->toLatLon(new Xy($xy->x, $xy->y + $offset));
        }

        return $points;
    }

    /** T-PLAN-09 */
    public function testRefinementInsertsAPointInTheMiddleOfADivergenceAndTheDivergenceDisappears(): void
    {
        $gpx = $this->gentleTrack(30000.0);
        $plan0 = WaypointPlanner::plan($gpx, $this->planner);
        // A 2 km detour strictly between waypoints 2 and 3 (the router is free to leave the GPX there).
        $from = $plan0->waypoints[2]->gpxPosM + 1000.0;
        $to = $plan0->waypoints[3]->gpxPosM - 1000.0;
        $provider = new FakeRoutingProvider($gpx);
        $provider->addDetour($from, $to, $this->sidewaysDetour($gpx, $from, $to, 400.0), 'highway=track');

        [$route0] = $this->route($provider, $plan0);

        $divergences = WaypointPlanner::divergences($gpx, $route0->track(), $this->planner);
        self::assertCount(1, $divergences);
        self::assertGreaterThan(1500.0, $divergences[0]->lengthM());
        self::assertGreaterThan(300.0, $divergences[0]->maxDistanceM);
        self::assertGreaterThan($plan0->waypoints[2]->gpxPosM, $divergences[0]->fromM);
        self::assertLessThan($plan0->waypoints[3]->gpxPosM, $divergences[0]->toM);

        $plan1 = ReferenceBuilder::projectWaypoints($plan0, $route0);
        $plan2 = WaypointPlanner::refine($gpx, $route0->track(), $plan1, $this->planner);

        self::assertNotNull($plan2);
        self::assertSame($plan1->count() + 1, $plan2->count());
        $new = array_values(array_filter($plan2->waypoints, static fn (Waypoint $w): bool => $w->refPosM === null));
        self::assertCount(1, $new);
        self::assertEqualsWithDelta($divergences[0]->midM(), $new[0]->gpxPosM, 15.0);
        self::assertFalse($new[0]->risky);

        [$route1] = $this->route($provider, $plan2);
        self::assertSame([], WaypointPlanner::divergences($gpx, $route1->track(), $this->planner), 'the extra via point forces the route back onto the GPX');
        self::assertNull(WaypointPlanner::refine($gpx, $route1->track(), ReferenceBuilder::projectWaypoints($plan2, $route1), $this->planner));
    }

    /** T-PLAN-10 */
    public function testDivergenceThatAlreadyContainsAWaypointOnlyMarksIt(): void
    {
        $gpx = $this->gentleTrack(20000.0);
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        $at = $plan->waypoints[2]->gpxPosM;
        $provider = new FakeRoutingProvider($gpx);
        $provider->addShift($at - 1000.0, $at + 1000.0, 0.0, 100.0); // waypoint 2 is routed 100 m beside the GPX

        [$route] = $this->route($provider, $plan);

        $divergences = WaypointPlanner::divergences($gpx, $route->track(), $this->planner);
        self::assertCount(1, $divergences);
        self::assertGreaterThan(90.0, $divergences[0]->maxDistanceM);
        self::assertLessThan($at, $divergences[0]->fromM);
        self::assertGreaterThan($at, $divergences[0]->toM);

        $projected = ReferenceBuilder::projectWaypoints($plan, $route);
        self::assertNull(WaypointPlanner::refine($gpx, $route->track(), $projected, $this->planner), 'no new point');

        $marked = WaypointPlanner::markSuspicious($projected, $divergences);
        $flags = array_map(static fn (Waypoint $w): bool => $w->suspicious, $marked->waypoints);
        $expected = array_fill(0, $plan->count(), false);
        $expected[2] = true;
        self::assertSame($expected, $flags);
        self::assertFalse(WaypointPlanner::markSuspicious($marked, [])->waypoints[2]->suspicious, 'flags are recomputed, not accumulated');
    }

    public function testRefinementRespectsMinimumSpacingAndSmallDivergencesAreIgnored(): void
    {
        $gpx = $this->gentleTrack(20000.0);

        $tiny = new FakeRoutingProvider($gpx);
        $tiny->addShift(7000.0, 7060.0, 0.0, 100.0); // 60 m: shorter than gpx_min_stretch_m
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        [$route] = $this->route($tiny, $plan);
        self::assertSame([], WaypointPlanner::divergences($gpx, $route->track(), $this->planner));

        $at = $plan->waypoints[1]->gpxPosM;
        $close = new FakeRoutingProvider($gpx);
        $close->addShift($at + 400.0, $at + 800.0, 0.0, 100.0); // its middle is about 600 m from waypoint 1
        [$routeClose] = $this->route($close, $plan);
        $strict = new PlannerConfig(refineMinSpacingM: 900.0);
        $projected = ReferenceBuilder::projectWaypoints($plan, $routeClose);
        self::assertNull(WaypointPlanner::refine($gpx, $routeClose->track(), $projected, $strict));
        self::assertNotNull(WaypointPlanner::refine($gpx, $routeClose->track(), $projected, $this->planner));
    }

    /** T-PLAN-11 */
    public function testProjectedWaypointsLieOnTheRouteWithMonotonicPositions(): void
    {
        $gpx = $this->gentleTrack(30000.0);
        $provider = new FakeRoutingProvider($gpx);
        $provider->addShift(8000.0, 12000.0, 15.0, 25.0);
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        [$route] = $this->route($provider, $plan);

        $projected = ReferenceBuilder::projectWaypoints($plan, $route);

        self::assertSame($plan->count(), $projected->count());
        $projection = Projection::forPoints($route->geometry);
        $index = new SegmentIndex($projection->toXyAll($route->geometry), 50.0);
        $previous = -1.0;
        foreach ($projected->waypoints as $i => $waypoint) {
            self::assertNotNull($waypoint->refPosM);
            self::assertGreaterThanOrEqual($previous, $waypoint->refPosM);
            $previous = $waypoint->refPosM;
            $hit = $index->nearestBruteForce($projection->toXy($waypoint->point));
            self::assertNotNull($hit);
            self::assertLessThan(0.5, $hit->distance, 'waypoint ' . $i);
            self::assertSame($plan->waypoints[$i]->gpxPosM, $waypoint->gpxPosM);
            self::assertSame($plan->waypoints[$i]->locked, $waypoint->locked);
        }
        self::assertSame(0.0, $projected->waypoints[0]->refPosM);
        self::assertEqualsWithDelta($route->geometryLengthM(), $projected->waypoints[$projected->count() - 1]->refPosM, 1e-6);

        foreach ($route->snaps as $snap) {
            self::assertTrue($snap->matched);
            self::assertLessThan(35.0, $snap->distanceM);
        }
    }

    public function testLoopWaypointsStayInOrderEvenWhenStartAndEndCoincide(): void
    {
        $gpx = $this->fixtureTrack('loop_10km.gpx');
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        [$route] = $this->route(new FakeRoutingProvider($gpx), $plan);

        $positions = array_map(static fn ($snap): float => $snap->refPosM, $route->snaps);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
        self::assertSame(0.0, $positions[0]);
        self::assertEqualsWithDelta($route->geometryLengthM(), $positions[count($positions) - 1], 1e-6);
        self::assertGreaterThan(9000.0, $positions[count($positions) - 1]);
    }

    /** T-PLAN-12 */
    public function testAssemblingChunksHasNoDuplicateBoundaryPointsAndCorrectOffsets(): void
    {
        $gpx = $this->gentleTrack(120000.0);
        $provider = new FakeRoutingProvider($gpx);
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        $chunks = ChunkPlanner::chunks($plan, $this->chunking);
        self::assertCount(3, $chunks);

        $results = [];
        foreach ($chunks as $chunk) {
            $results[] = $provider->route(new RoutingRequest(ChunkPlanner::points($chunk, $plan), 'fastbike'));
        }
        $route = ReferenceBuilder::assemble($results, $plan, $chunks);

        $expectedPoints = array_sum(array_map(static fn (RoutingResult $r): int => count($r->geometry), $results)) - 2;
        self::assertCount($expectedPoints, $route->geometry, 'the first point of each following chunk is dropped');
        for ($i = 1, $n = count($route->geometry); $i < $n; $i++) {
            self::assertGreaterThan(0.5, Haversine::distance($route->geometry[$i - 1], $route->geometry[$i]), 'no duplicate point at index ' . $i);
        }

        $sum = array_sum(array_map(static fn (RoutingResult $r): float => $r->lengthM, $results));
        self::assertEqualsWithDelta($sum, $route->lengthM, 1e-6);
        self::assertEqualsWithDelta($sum, $route->geometryLengthM(), 0.01, 'length = sum of the chunk lengths');

        self::assertCount(3, $route->chunkSpans);
        self::assertSame(0.0, $route->chunkSpans[0]->startM);
        self::assertEqualsWithDelta($results[0]->lengthM, $route->chunkSpans[0]->endM, 0.01);
        self::assertEqualsWithDelta($route->chunkSpans[0]->endM, $route->chunkSpans[1]->startM, 1e-9);
        self::assertEqualsWithDelta($results[0]->lengthM + $results[1]->lengthM, $route->chunkSpans[1]->endM, 0.01);

        self::assertCount(3, $route->waySegments);
        foreach ($route->waySegments as $i => $segment) {
            self::assertEqualsWithDelta($route->chunkSpans[$i]->startM, $segment->fromM, 0.01);
            self::assertEqualsWithDelta($route->chunkSpans[$i]->endM, $segment->toM, 0.01);
        }
        self::assertSame('FakeRouter-1.0', $route->engineVersion);
        self::assertCount($plan->count(), $route->snaps);
    }

    public function testWaySegmentsAreRescaledToGeometryMetresAndKeepTheirTags(): void
    {
        $gpx = $this->gentleTrack(8000.0);
        $plan = new WaypointPlan([
            new Waypoint($gpx->points[0], 0.0, null, true),
            new Waypoint($gpx->pointAt(4000.0), 4000.0),
            new Waypoint($gpx->points[$gpx->count() - 1], $gpx->length(), null, true),
        ]);
        $chunks = [new Chunk(0, 0, 1, 4000.0), new Chunk(1, 1, 2, 4000.0)];

        $results = [];
        foreach ([[0.0, 4000.0], [4000.0, $gpx->length()]] as $i => [$from, $to]) {
            $geometry = $gpx->slice($from, $to);
            $length = Haversine::length($geometry);
            $engineLength = $length * 1.0015; // BRouter reports a slightly longer track-length
            $results[] = new RoutingResult(
                $geometry,
                $engineLength,
                [new WaySegment(0.0, $engineLength / 2, 'highway=a' . $i), new WaySegment($engineLength / 2, $engineLength, 'highway=b' . $i)],
                'BRouter-1.7.11',
                100,
                1000,
            );
        }
        $route = ReferenceBuilder::assemble($results, $plan, $chunks);

        self::assertCount(4, $route->waySegments);
        self::assertEqualsWithDelta($route->geometryLengthM(), $route->waySegments[3]->toM, 0.01);
        self::assertEqualsWithDelta($route->waySegments[1]->toM, $route->waySegments[2]->fromM, 1e-6);
        self::assertSame(['highway=a0', 'highway=b0', 'highway=a1', 'highway=b1'], array_map(static fn (WaySegment $s): string => $s->waytags, $route->waySegments));
        self::assertEqualsWithDelta($results[0]->lengthM + $results[1]->lengthM, $route->lengthM, 1e-6);
        self::assertSame(200, $route->durationMs);
        self::assertSame(2000, $route->responseBytes);
    }

    public function testBoundaryPointsFurtherApartThanOneMetreAreKept(): void
    {
        $a = [new LatLon(39.5, 2.5), new LatLon(39.5, 2.51)];
        $b = [new LatLon(39.50002, 2.51), new LatLon(39.5, 2.52)]; // first point about 2.2 m north of the end of $a
        $plan = new WaypointPlan([
            new Waypoint($a[0], 0.0, null, true),
            new Waypoint($a[1], 860.0),
            new Waypoint($b[1], 1720.0, null, true),
        ]);
        $chunks = [new Chunk(0, 0, 1, 860.0), new Chunk(1, 1, 2, 860.0)];
        $route = ReferenceBuilder::assemble(
            [new RoutingResult($a, Haversine::length($a), [], 'e', 0, 0), new RoutingResult($b, Haversine::length($b), [], 'e', 0, 0)],
            $plan,
            $chunks,
        );

        self::assertCount(4, $route->geometry);
    }

    public function testAssembleRejectsInconsistentInput(): void
    {
        $gpx = $this->gentleTrack(8000.0);
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        $chunks = ChunkPlanner::chunks($plan, $this->chunking);
        $result = (new FakeRoutingProvider($gpx))->route(new RoutingRequest(ChunkPlanner::points($chunks[0], $plan), 'fastbike'));

        $this->expectException(InvalidArgumentException::class);
        ReferenceBuilder::assemble([$result, $result], $plan, $chunks);
    }

    public function testMultiChunkSnapsAreExactAtChunkBoundariesAndMonotonic(): void
    {
        $gpx = $this->gentleTrack(120000.0);
        $plan = WaypointPlanner::plan($gpx, $this->planner);
        [$route, $chunks] = $this->route(new FakeRoutingProvider($gpx), $plan);

        self::assertCount(3, $chunks);
        foreach ($chunks as $i => $chunk) {
            self::assertEqualsWithDelta($route->chunkSpans[$i]->endM, $route->snaps[$chunk->endIndex]->refPosM, 1e-9);
        }
        $previous = -1.0;
        foreach ($route->snaps as $i => $snap) {
            self::assertSame($i, $snap->waypointIndex);
            self::assertGreaterThanOrEqual($previous, $snap->refPosM);
            self::assertLessThan(1.0, $snap->distanceM, 'the fake router goes exactly through every waypoint');
            $previous = $snap->refPosM;
        }
    }
}
