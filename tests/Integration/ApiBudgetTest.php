<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Track;
use App\Routing\DataVersion;
use App\Routing\FakeRoutingProvider;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use App\Tests\Support\TimedRoutingProvider;
use PHPUnit\Framework\TestCase;

/**
 * TEST_PLAN §4 – yearly BRouter budget simulation with FrozenClock.
 * FakeRoutingProvider stands in for BRouter; TimedRoutingProvider asserts pause and no parallelism.
 */
final class ApiBudgetTest extends TestCase
{
    /**
     * @return array{requests:int,maxPerDay:int,minPause:float,maxInFlight:int}
     */
    private function simulateWeeks(int $routes, int $weeks, int $changeEveryDays): array
    {
        $points = GeoFactory::fromMetres([[0, 0], [312000, 0]]);
        $fake = new FakeRoutingProvider(new Track($points));
        $fake->setDataVersion(new DataVersion('fp-day-0', Time::parse('2027-01-01T00:00:00Z')));
        $fake->setProfileHash('profile-hash-v1');

        $h = new JobHarness(
            configExtra: [
                'cron' => ['scheduled_window' => '00:00-23:59', 'time_budget_s' => 55, 'lease_s' => 90],
                'limits' => ['brouter_per_day' => 150],
                'backup' => ['hour_local' => 23],
                'planner' => ['max_refine_iterations' => 0],
                'attribution' => ['enabled' => false],
            ],
            fake: $fake,
            timeRequests: true,
            requestDurationS: 0.0,
            pauseS: 5.0,
        );
        self::assertInstanceOf(TimedRoutingProvider::class, $h->timed);

        $ids = [];
        for ($i = 0; $i < $routes; $i++) {
            $ids[] = RouteHarness::activeRoute($h, $points, 'Route ' . $i);
        }

        $baseline = count($fake->requests());
        $h->timed->routeStartedAt = [];
        $h->timed->maxInFlight = 0;

        $h->clock->set('2027-01-22T02:00:00Z');
        $dayCounts = [];

        for ($week = 0; $week < $weeks; $week++) {
            $dayIndex = $week * 7;
            if ($changeEveryDays === 1) {
                $fake->setDataVersion(new DataVersion('fp-w' . $week, $h->clock->now()));
            } else {
                $block = intdiv($dayIndex, max(1, $changeEveryDays));
                $fake->setDataVersion(new DataVersion('fp-block-' . $block, $h->clock->now()));
            }

            foreach ($ids as $id) {
                $h->routes->setSchedule($id, null, Time::iso($h->clock->now()->modify('-1 minute')), null);
            }

            $dayStartRequests = count($fake->requests());
            for ($guard = 0; $guard < $routes * 40; $guard++) {
                $before = count($fake->requests());
                $h->scheduler->enqueueDue();
                $result = $h->runner->runLocked(55);
                $grew = count($fake->requests()) > $before;
                if (!$grew && ($result === null || ($result['steps'] === 0 && $result['mails'] === 0))
                    && $h->runs->nextQueued() === null && $h->runs->nextInProgress() === null) {
                    break;
                }
            }
            $added = count($fake->requests()) - $dayStartRequests;
            $day = $h->clock->now()->format('Y-m-d');
            $dayCounts[$day] = ($dayCounts[$day] ?? 0) + $added;

            $h->clock->advance('+7 days');
        }

        $pauses = [];
        $started = $h->timed->routeStartedAt;
        for ($i = 1; $i < count($started); $i++) {
            $gap = $started[$i] - $started[$i - 1];
            if ($gap < 3600.0) {
                $pauses[] = $gap;
            }
        }

        return [
            'requests' => count($fake->requests()) - $baseline,
            'maxPerDay' => $dayCounts === [] ? 0 : max($dayCounts),
            'minPause' => $pauses === [] ? INF : min($pauses),
            'maxInFlight' => $h->timed->maxInFlight,
        ];
    }

    /** Scenario A — 1 route, data changes every week → ~52×7 requests */
    public function testScenarioAOneRouteDailyChanges(): void
    {
        $stats = $this->simulateWeeks(1, 52, 1);
        self::assertEqualsWithDelta(364, $stats['requests'], 7);
        self::assertLessThanOrEqual(7, $stats['maxPerDay']);
        self::assertLessThanOrEqual(1, $stats['maxInFlight']);
        if ($stats['requests'] > 1 && $stats['minPause'] !== INF) {
            self::assertGreaterThanOrEqual(5.0, $stats['minPause']);
        }
    }

    /** Scenario B — 10 routes, always changed */
    public function testScenarioBTenRoutesDailyChanges(): void
    {
        $stats = $this->simulateWeeks(10, 52, 1);
        self::assertEqualsWithDelta(3640, $stats['requests'], 70);
        self::assertLessThanOrEqual(150, $stats['maxPerDay']);
        self::assertLessThanOrEqual(1, $stats['maxInFlight']);
        if ($stats['requests'] > 1 && $stats['minPause'] !== INF) {
            self::assertGreaterThanOrEqual(5.0, $stats['minPause']);
        }
    }

    /** Scenario C — 10 routes, fingerprint changes every 14 days (+ force full after 28 d) */
    public function testScenarioCTenRoutesChangeEvery14Days(): void
    {
        $stats = $this->simulateWeeks(10, 52, 14);
        self::assertLessThan(3200, $stats['requests']);
        self::assertGreaterThan(800, $stats['requests']);
        self::assertLessThanOrEqual(150, $stats['maxPerDay']);
        self::assertLessThanOrEqual(1, $stats['maxInFlight']);
        if ($stats['requests'] > 1 && $stats['minPause'] !== INF) {
            self::assertGreaterThanOrEqual(5.0, $stats['minPause']);
        }
    }
}
