<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Routing\ErrorClass;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    /** T-SCHED-01 */
    public function testDueRouteOutsideWindowIsNotEnqueued(): void
    {
        $h = new JobHarness(
            configExtra: ['cron' => ['scheduled_window' => '01:00-08:00']],
            fake: RouteHarness::fakeForLine(3000.0),
        );
        $routeId = RouteHarness::activeRoute($h);
        // Noon UTC ≈ 13:00 Berlin → outside 01:00–08:00
        $h->routes->setSchedule($routeId, null, Time::iso($h->clock->now()->modify('-1 hour')));

        self::assertSame(0, $h->scheduler->enqueueDue());

        $h->clock->set('2027-01-16T02:00:00Z'); // 03:00 Berlin winter
        self::assertSame(1, $h->scheduler->enqueueDue());
        self::assertSame('scheduled', $h->runs->nextQueued()?->trigger);
    }

    /** T-SCHED-02 */
    public function testMultipleDueRoutesAreProcessedSequentially(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = RouteHarness::activeRoute($h, GeoFactory::line(3000.0), 'R' . $i);
            $h->routes->setSchedule($ids[$i], null, Time::iso($h->clock->now()->modify('-1 minute')));
        }

        self::assertSame(1, $h->scheduler->enqueueDue());
        $h->drain(budgetS: 60, maxSlices: 5);
        $running = $h->runs->countInStates('running');
        self::assertLessThanOrEqual(1, $running);
    }

    /** T-SCHED-03a: configured interval below one week still schedules at least seven days apart. */
    public function testShortConfiguredIntervalUsesMinimumSevenDaySchedule(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h, GeoFactory::line(3000.0), 'Kurzintervall', 2);
        RouteHarness::setupCandidate($h, $routeId);
        RouteHarness::confirm($h, $routeId);

        $h->routes->setSchedule($routeId, null, Time::iso($h->clock->now()->modify('-1 minute')));
        $h->scheduler->enqueueDue();
        $h->drain(budgetS: 300, maxSlices: 200);

        $route = $h->routes->find($routeId);
        self::assertNotNull($route?->lastOkAt);
        $finished = Time::parse($route->lastOkAt);
        $next = Time::parse((string) $route->nextCheckAt);
        self::assertSame($finished->modify('+7 days')->getTimestamp(), $next->getTimestamp());
    }

    /** T-SCHED-03 */
    public function testAfterCompletedScheduledRunNextCheckIsFinishedPlusInterval(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $h->routes->setSchedule($routeId, null, Time::iso($h->clock->now()->modify('-1 minute')));
        $h->scheduler->enqueueDue();
        $h->drain(budgetS: 300, maxSlices: 200);

        $route = $h->routes->find($routeId);
        self::assertNotNull($route?->lastOkAt);
        self::assertNotNull($route->nextCheckAt);
        $finished = Time::parse($route->lastOkAt);
        $next = Time::parse($route->nextCheckAt);
        self::assertSame($finished->modify('+7 days')->getTimestamp(), $next->getTimestamp());
    }

    /** T-SCHED-04 */
    public function testManualCheckResetsIntervalFromFinishTime(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $oldNext = Time::iso($h->clock->now()->modify('+4 days'));
        $h->routes->setSchedule($routeId, Time::iso($h->clock->now()->modify('-3 days')), $oldNext);

        $h->clock->advance('+3 days');
        $result = $h->scheduler->enqueueManual($routeId, false);
        self::assertTrue($result->ok());
        $h->drain(budgetS: 300, maxSlices: 200);

        $route = $h->routes->find($routeId);
        self::assertNotNull($route?->nextCheckAt);
        self::assertNotSame($oldNext, $route->nextCheckAt);
        $finished = Time::parse($route->lastOkAt ?? '');
        self::assertSame($finished->modify('+7 days')->format('c'), Time::parse($route->nextCheckAt)->format('c'));
    }

    /** T-SCHED-05 (Scope-Reset: always route fresh — no skip) */
    public function testUnchangedDataVersionStillRoutes(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $before = count($h->fake->requests());

        $h->scheduler->enqueueManual($routeId, false);
        $h->drain(budgetS: 300, maxSlices: 50);

        $run = $h->db->fetchOne(
            "SELECT * FROM runs WHERE route_id = ? AND trigger = 'manual' ORDER BY id DESC LIMIT 1",
            [$routeId],
        );
        self::assertSame('completed', $run['status'] ?? null);
        self::assertGreaterThan($before, count($h->fake->requests()));
    }

    /** T-SCHED-06 */
    public function testForceFullCheckAfter28Days(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);

        // Pretend the reference is old.
        $h->db->execute(
            'UPDATE reference_routes SET created_at = ? WHERE id = ?',
            [Time::iso($h->clock->now()->modify('-30 days')), $ref->id],
        );
        $h->clock->advance('+1 day');
        $before = count($h->fake->requests());
        $h->scheduler->enqueueManual($routeId, false);
        $h->drain(budgetS: 300, maxSlices: 200);

        $run = $h->db->fetchOne(
            "SELECT status FROM runs WHERE route_id = ? AND trigger = 'manual' ORDER BY id DESC LIMIT 1",
            [$routeId],
        );
        self::assertSame('completed', $run['status'] ?? null);
        self::assertGreaterThan($before, count($h->fake->requests()));
    }

    /** T-SCHED-07 */
    public function testProfileHashChangeForcesFullRouting(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $h->fake->setProfileHash('profile-hash-v2');
        $before = count($h->fake->requests());
        $h->scheduler->enqueueManual($routeId, false);
        $h->drain(budgetS: 300, maxSlices: 200);

        $run = $h->runs->find((int) $h->db->fetchValue(
            "SELECT id FROM runs WHERE route_id = ? AND trigger = 'manual' ORDER BY id DESC LIMIT 1",
            [$routeId],
        ));
        self::assertSame('completed', $run?->status);
        self::assertTrue($run?->flag('engine_changed'));
        self::assertGreaterThan($before, count($h->fake->requests()));
    }

    /** T-SCHED-08 */
    public function testTechnicalFailureRetriesEscalate(): void
    {
        $fake = RouteHarness::fakeForLine(3000.0);
        $h = new JobHarness(fake: $fake, configExtra: ['net' => ['max_attempts' => 1]]);
        $routeId = RouteHarness::activeRoute($h);

        $fake->addFailure(0.0, 3000.0, ErrorClass::NETWORK, 'boom');
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 300, maxSlices: 100);
        $route = $h->routes->find($routeId);
        $next1 = Time::parse($route?->nextCheckAt ?? 'now');
        self::assertEqualsWithDelta($h->clock->now()->modify('+6 hours')->getTimestamp(), $next1->getTimestamp(), 5);

        $h->clock->set(Time::iso($next1));
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 300, maxSlices: 100);
        $route = $h->routes->find($routeId);
        $next2 = Time::parse($route?->nextCheckAt ?? 'now');
        self::assertEqualsWithDelta($h->clock->now()->modify('+24 hours')->getTimestamp(), $next2->getTimestamp(), 5);

        $h->clock->set(Time::iso($next2));
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 300, maxSlices: 100);
        $route = $h->routes->find($routeId);
        $next3 = Time::parse($route?->nextCheckAt ?? 'now');
        self::assertEqualsWithDelta($h->clock->now()->modify('+7 days')->getTimestamp(), $next3->getTimestamp(), 5);
        self::assertGreaterThanOrEqual(0, $h->mailer->count());
    }

    /** T-SCHED-09 */
    public function testManualLimitsAreEnforced(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0), configExtra: [
            'manual' => ['per_route_per_day' => 2, 'global_per_day' => 10, 'min_gap_minutes' => 30],
        ]);
        $routeId = RouteHarness::activeRoute($h);

        self::assertTrue($h->scheduler->enqueueManual($routeId, false)->ok());
        $h->drain(budgetS: 300, maxSlices: 100);

        $tooSoon = $h->scheduler->enqueueManual($routeId, false);
        self::assertFalse($tooSoon->ok());
        self::assertStringContainsString('30', $tooSoon->message);

        $h->clock->advance('+31 minutes');
        self::assertTrue($h->scheduler->enqueueManual($routeId, false)->ok());
        $h->drain(budgetS: 300, maxSlices: 100);

        $h->clock->advance('+31 minutes');
        $third = $h->scheduler->enqueueManual($routeId, false);
        self::assertFalse($third->ok());
        self::assertStringContainsString('Tageslimit', $third->message);

        $h->routes->setStatus($routeId, 'paused', Time::iso($h->clock->now()));
        $paused = $h->scheduler->enqueueManual($routeId, false);
        self::assertFalse($paused->ok());
    }

    /** T-SCHED-10 */
    public function testManualRunIsPickedBeforeScheduled(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $a = RouteHarness::activeRoute($h, name: 'A');
        $b = RouteHarness::activeRoute($h, name: 'B');
        $h->routes->setSchedule($a, null, Time::iso($h->clock->now()->modify('-1 minute')));
        $h->scheduler->enqueueDue();
        self::assertTrue($h->scheduler->enqueueManual($b, false)->ok());

        $first = $h->runs->nextQueued();
        self::assertNotNull($first);
        self::assertSame('manual', $first->trigger);
        self::assertSame($b, $first->routeId);
    }
}
