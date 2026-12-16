<?php

declare(strict_types=1);

namespace App\Tests\Unit\Routing;

use App\Geo\BoundingBox;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Track;
use App\Geo\Xy;
use App\Routing\DataVersion;
use App\Routing\ErrorClass;
use App\Routing\FakeRoutingProvider;
use App\Routing\RoutingException;
use App\Routing\RoutingRequest;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\TempDir;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FakeRoutingProviderTest extends TestCase
{
    private Track $base;

    protected function setUp(): void
    {
        $this->base = new Track(GeoFactory::line(10000.0));
    }

    private function request(float ...$positions): RoutingRequest
    {
        return new RoutingRequest(array_map(fn (float $p): LatLon => $this->base->pointAt($p), array_values($positions)), 'fastbike');
    }

    /** @return list<LatLon> */
    private function detourPoints(float $from, float $to, float $northM): array
    {
        $projection = GeoFactory::projection();
        $points = [];
        foreach ([[$from, 0.0], [($from + $to) / 2, $northM], [$to, 0.0]] as [$position, $offset]) {
            $xy = $projection->toXy($this->base->pointAt($position));
            $points[] = $projection->toLatLon(new Xy($xy->x, $xy->y + $offset));
        }

        return $points;
    }

    public function testRoutesAlongTheBase(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $result = $fake->route($this->request(1000.0, 4000.0));

        self::assertEqualsWithDelta(3000.0, $result->lengthM, 0.5);
        self::assertEqualsWithDelta(Haversine::length($result->geometry), $result->lengthM, 1e-6);
        self::assertLessThan(1.0, Haversine::distance($result->geometry[0], $this->base->pointAt(1000.0)));
        self::assertCount(1, $result->waySegments);
        self::assertSame(0.0, $result->waySegments[0]->fromM);
        self::assertEqualsWithDelta($result->lengthM, $result->waySegments[0]->toM, 1e-6);
        self::assertSame('FakeRouter-1.0', $result->engineVersion);
        self::assertSame('fake', $fake->name());
        self::assertSame(15, $fake->maxPointsPerRequest());
        self::assertCount(1, $fake->requests());
    }

    public function testDetourIsAppliedBetweenViaPointsButForcedOutWhenAViaPointIsInside(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addDetour(4000.0, 6000.0, $this->detourPoints(4000.0, 6000.0, 300.0), 'highway=track');

        $free = $fake->route($this->request(2000.0, 8000.0));
        self::assertGreaterThan(6050.0, $free->lengthM, 'the detour is longer than the 2 km it replaces');
        self::assertCount(3, $free->waySegments);
        self::assertSame('highway=track', $free->waySegments[1]->waytags);
        self::assertEqualsWithDelta($free->lengthM, $free->waySegments[2]->toM, 1e-6);

        $forced = $fake->route($this->request(2000.0, 5000.0, 8000.0));
        self::assertEqualsWithDelta(6000.0, $forced->lengthM, 1.0);
        self::assertCount(1, $forced->waySegments);

        $notSpanned = $fake->route($this->request(2000.0, 5000.0));
        self::assertEqualsWithDelta(3000.0, $notSpanned->lengthM, 1.0, 'a request that ends inside the detour is forced onto the base');

        $outside = $fake->route($this->request(0.0, 3000.0));
        self::assertEqualsWithDelta(3000.0, $outside->lengthM, 1.0);
    }

    public function testDetourWithoutViaForcingAppliesEvenWithAPointInside(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addDetour(4000.0, 6000.0, $this->detourPoints(4000.0, 6000.0, 300.0), 'highway=track', false);

        self::assertGreaterThan(6050.0, $fake->route($this->request(2000.0, 5000.0, 8000.0))->lengthM);
    }

    public function testShiftMovesBasePointsSideways(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addShift(3000.0, 5000.0, 0.0, 50.0);
        $result = $fake->route($this->request(0.0, 8000.0));

        $max = 0.0;
        foreach ($result->geometry as $point) {
            $max = max($max, $point->lat - GeoFactory::ORIGIN_LAT);
        }
        self::assertEqualsWithDelta(50.0 / 111195.0, $max, 1e-6);
        self::assertEqualsWithDelta($result->lengthM, $result->waySegments[0]->toM, 1e-6);
    }

    public function testFailuresCanBeLimitedToANumberOfRequests(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addFailure(4000.0, 6000.0, ErrorClass::ROUTING_FAILURE, 'island', 1);

        try {
            $fake->route($this->request(2000.0, 8000.0));
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame(ErrorClass::ROUTING_FAILURE, $e->class);
            self::assertSame('island', $e->getMessage());
        }
        self::assertEqualsWithDelta(6000.0, $fake->route($this->request(2000.0, 8000.0))->lengthM, 1.0, 'the failure was used up');
        self::assertCount(2, $fake->requests());

        $always = new FakeRoutingProvider($this->base);
        $always->addFailure(0.0, 10000.0, ErrorClass::NETWORK, 'down');
        $this->expectException(RoutingException::class);
        $always->route($this->request(100.0, 200.0));
    }

    public function testFailureOutsideTheRequestedRangeDoesNotApply(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addFailure(8000.0, 9000.0, ErrorClass::HTTP_5XX);

        self::assertEqualsWithDelta(1000.0, $fake->route($this->request(0.0, 1000.0))->lengthM, 1.0);
    }

    public function testOutAndBackRequestsProgressAlongTheTrack(): void
    {
        $base = new Track(GeoFactory::outAndBack(3000.0));
        $fake = new FakeRoutingProvider($base);
        $points = [$base->pointAt(0.0), $base->pointAt(3000.0), $base->pointAt(6000.0)];
        $result = $fake->route(new RoutingRequest($points, 'fastbike'));

        self::assertEqualsWithDelta(6000.0, $result->lengthM, 1.0, 'goes out and comes back');
    }

    public function testRejectsInvalidRequestsAndScenarios(): void
    {
        $fake = new FakeRoutingProvider($this->base, maxPoints: 3);
        try {
            $fake->route($this->request(1.0));
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException) {
        }
        try {
            $fake->route($this->request(1.0, 2.0, 3.0, 4.0));
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException) {
        }
        try {
            $fake->addDetour(5.0, 1.0, []);
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        FakeRoutingProvider::fromScenario(['detours' => []]);
    }

    public function testScenarioFileRoundTrip(): void
    {
        $tmp = new TempDir();
        try {
            $scenario = [
                'base' => Polyline::encode($this->base->points),
                'engine_version' => 'Fake-2',
                'max_points' => 7,
                'data_version' => ['fingerprint' => 'E0_N35.rd5@2027-01-01T00:00:00Z', 'snapshot_time' => '2026-12-30T00:00:00Z'],
                'profile_hash' => 'abc',
                'detours' => [['from_m' => 4000, 'to_m' => 6000, 'polyline' => Polyline::encode($this->detourPoints(4000.0, 6000.0, 300.0)), 'waytags' => 'highway=path']],
                'shifts' => [['from_m' => 0, 'to_m' => 100, 'dx_m' => 0, 'dy_m' => 1]],
                'failures' => [['from_m' => 9000, 'to_m' => 9500, 'class' => 'ENGINE_TIMEOUT', 'message' => 'killed', 'times' => 2]],
            ];
            $path = $tmp->path . '/fake_scenario.json';
            file_put_contents($path, json_encode($scenario, JSON_THROW_ON_ERROR));

            $fake = FakeRoutingProvider::fromScenarioFile($path);

            self::assertSame(7, $fake->maxPointsPerRequest());
            self::assertSame('abc', $fake->profileHash('fastbike'));
            $version = $fake->dataVersion(new BoundingBox(39.5, 2.5, 39.6, 2.6));
            self::assertInstanceOf(DataVersion::class, $version);
            self::assertSame('E0_N35.rd5@2027-01-01T00:00:00Z', $version->fingerprint);
            self::assertNotNull($version->snapshotTime);
            self::assertSame('2026-12-30T00:00:00Z', Time::iso($version->snapshotTime));

            $result = $fake->route($this->request(2000.0, 8000.0));
            self::assertSame('Fake-2', $result->engineVersion);
            self::assertSame('highway=path', $result->waySegments[1]->waytags);

            $this->expectException(RuntimeException::class);
            FakeRoutingProvider::fromScenarioFile($tmp->path . '/missing.json');
        } finally {
            $tmp->remove();
        }
    }

    public function testResetRestoresThePlainBase(): void
    {
        $fake = new FakeRoutingProvider($this->base);
        $fake->addDetour(4000.0, 6000.0, $this->detourPoints(4000.0, 6000.0, 300.0));
        $fake->addFailure(0.0, 10000.0, ErrorClass::NETWORK);
        $fake->reset();

        self::assertEqualsWithDelta(8000.0, $fake->route($this->request(1000.0, 9000.0))->lengthM, 1.0);
        self::assertNull($fake->dataVersion(new BoundingBox(0, 0, 1, 1)));
        self::assertNull($fake->profileHash('x'));
    }
}
