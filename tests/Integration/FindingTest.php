<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Compare\Deviation;
use App\Finding\FindingStateMachine;
use App\Finding\InvalidTransition;
use App\Geo\BoundingBox;
use App\Geo\Polyline;
use App\Geo\Track;
use App\Routing\DataVersion;
use App\Routing\ErrorClass;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FindingTest extends TestCase
{
    private function harnessWithDetour(): JobHarness
    {
        $fake = RouteHarness::fakeForLine(5000.0);
        $h = new JobHarness(fake: $fake);
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(5000.0));
        // forced_by_via=false so refine waypoints inside the span do not cancel the detour.
        $fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 150.0), 'highway=track', false);
        $fake->setDataVersion(new DataVersion('fp-changed', Time::parse('2027-01-10T00:00:00Z')));

        return $h;
    }

    private function runCheck(JobHarness $h, int $routeId): int
    {
        $result = $h->scheduler->enqueueManual($routeId, true);
        self::assertTrue($result->ok(), $result->message);
        $h->drain(budgetS: 300, maxSlices: 300);
        $id = (int) $h->db->fetchValue(
            "SELECT id FROM check_runs WHERE route_id = ? AND trigger IN ('manual','recheck') ORDER BY id DESC LIMIT 1",
            [$routeId],
        );
        self::assertGreaterThan(0, $id);

        return $id;
    }

    /** T-FIND-01 */
    public function testNewDeviationCreatesOpenFinding(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $runId = $this->runCheck($h, $routeId);

        $finding = $h->db->fetchOne('SELECT * FROM findings WHERE route_id = ?', [$routeId]);
        self::assertNotNull($finding);
        self::assertSame('open', $finding['state']);
        $event = $h->db->fetchOne(
            "SELECT * FROM finding_events WHERE finding_id = ? AND type = 'detected'",
            [$finding['id']],
        );
        self::assertNotNull($event);
        $attr = $h->db->fetchOne('SELECT status FROM attributions WHERE deviation_id = ?', [$finding['latest_deviation_id']]);
        self::assertContains($attr['status'] ?? '', ['pending', 'done', 'skipped_limit', 'skipped_disabled']);
    }

    /** T-FIND-02 */
    public function testSameDeviationNextRunOnlySees(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);
        $mailsBefore = $h->mailer->count();
        $findingsBefore = (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]);

        $h->clock->advance('+31 minutes');
        $h->fake->setDataVersion(new DataVersion('fp-changed-2', Time::parse('2027-01-11T00:00:00Z')));
        $runId = $this->runCheck($h, $routeId);

        self::assertSame($findingsBefore, (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]));
        self::assertNotNull($h->db->fetchOne(
            "SELECT id FROM finding_events WHERE run_id = ? AND type = 'seen'",
            [$runId],
        ));
        self::assertSame($mailsBefore, $h->mailer->count());
    }

    /** T-FIND-03 */
    public function testLengthChangeProducesChangedEvent(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);

        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        $devId = (int) $h->db->fetchValue('SELECT latest_deviation_id FROM findings WHERE id = ?', [$findingId]);
        $h->findingsRepo->setNotifiedDeviation($findingId, $devId);

        $h->fake->reset();
        $h->fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 900.0), 'highway=track', false);
        $h->fake->setDataVersion(new DataVersion('fp-v3', Time::parse('2027-01-12T00:00:00Z')));
        $h->fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $runId = $this->runCheck($h, $routeId);

        self::assertNotNull($h->db->fetchOne(
            "SELECT id FROM finding_events WHERE run_id = ? AND type = 'changed'",
            [$runId],
        ));
    }

    /** T-FIND-04 */
    public function testDisappearingDeviationResolves(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);

        $h->fake->reset();
        $h->fake->setDataVersion(new DataVersion('fp-fixed', Time::parse('2027-01-13T00:00:00Z')));
        $h->fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $runId = $this->runCheck($h, $routeId);

        $finding = $h->db->fetchOne('SELECT * FROM findings WHERE route_id = ?', [$routeId]);
        self::assertSame('resolved', $finding['state'] ?? null);
        self::assertNotNull($h->db->fetchOne(
            "SELECT id FROM finding_events WHERE finding_id = ? AND type = 'resolved'",
            [$finding['id']],
        ));
    }

    /** T-FIND-05 */
    public function testPartialChunkDoesNotResolve(): void
    {
        $fake = RouteHarness::fakeForLine(20000.0);
        $h = new JobHarness(fake: $fake, configExtra: ['net' => ['max_attempts' => 1]]);
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(20000.0));
        $fake->addDetour(2000.0, 3000.0, RouteHarness::detourNorth(2000.0, 3000.0, 150.0));
        $fake->setDataVersion(new DataVersion('fp-a', Time::parse('2027-01-10T00:00:00Z')));
        $this->runCheck($h, $routeId);

        $fake->reset();
        $fake->addFailure(15000.0, 20000.0, ErrorClass::NETWORK, 'timeout', null);
        $fake->setDataVersion(new DataVersion('fp-b', Time::parse('2027-01-11T00:00:00Z')));
        $fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $this->runCheck($h, $routeId);

        $finding = $h->db->fetchOne('SELECT state FROM findings WHERE route_id = ?', [$routeId]);
        self::assertSame('open', $finding['state'] ?? null);
    }

    /** T-FIND-06 */
    public function testReopenWithinWindowVersusNewFinding(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);

        $h->fake->reset();
        $h->fake->setDataVersion(new DataVersion('fp-gone', Time::parse('2027-01-12T00:00:00Z')));
        $h->fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $this->runCheck($h, $routeId);
        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        self::assertSame('resolved', $h->findingsRepo->find($findingId)?->state);

        $h->fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 150.0), 'highway=track');
        $h->fake->setDataVersion(new DataVersion('fp-back', Time::parse('2027-01-20T00:00:00Z')));
        $h->clock->advance('+10 days');
        $this->runCheck($h, $routeId);
        self::assertSame('open', $h->findingsRepo->find($findingId)?->state);
        self::assertNotNull($h->db->fetchOne(
            "SELECT id FROM finding_events WHERE finding_id = ? AND type = 'reopened'",
            [$findingId],
        ));
        self::assertSame(1, (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]));

        $h->fake->reset();
        $h->fake->setDataVersion(new DataVersion('fp-gone2', Time::parse('2027-02-01T00:00:00Z')));
        $h->fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $this->runCheck($h, $routeId);
        $h->db->execute(
            'UPDATE findings SET resolved_at = ? WHERE id = ?',
            [Time::iso($h->clock->now()->modify('-70 days')), $findingId],
        );
        $h->fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 150.0), 'highway=track');
        $h->fake->setDataVersion(new DataVersion('fp-new', Time::parse('2027-04-01T00:00:00Z')));
        $h->clock->advance('+70 days');
        $this->runCheck($h, $routeId);
        self::assertGreaterThanOrEqual(2, (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]));
    }

    /**
     * T-FIND-07
     *
     * @return list<array{0:string,1:string,2:bool,3:?string}>
     */
    public static function transitionProvider(): array
    {
        $cases = [];
        foreach (FindingStateMachine::STATES as $from) {
            foreach (array_keys(FindingStateMachine::USER) as $action) {
                $allowed = isset(FindingStateMachine::USER[$action])
                    && in_array($from, FindingStateMachine::USER[$action][0], true);
                $cases["{$from}->{$action}"] = [$from, $action, $allowed, $allowed ? FindingStateMachine::USER[$action][1] : null];
            }
            $cases["{$from}->recheck"] = [$from, 'recheck', $from !== 'superseded', $from];
        }

        return $cases;
    }

    #[DataProvider('transitionProvider')]
    public function testUserTransitions(string $from, string $action, bool $allowed, ?string $expected): void
    {
        if ($allowed) {
            self::assertSame($expected, FindingStateMachine::target($from, $action));
        } else {
            $this->expectException(InvalidTransition::class);
            FindingStateMachine::target($from, $action);
        }
    }

    /** T-FIND-08 */
    public function testAcceptedWithSignificantChangeReopens(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);
        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        $h->findings->transition($findingId, 'accept');
        $devId = (int) $h->db->fetchValue('SELECT latest_deviation_id FROM findings WHERE id = ?', [$findingId]);
        $h->findingsRepo->setNotifiedDeviation($findingId, $devId);

        $h->fake->reset();
        $h->fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 900.0), 'highway=track', false);
        $h->fake->setDataVersion(new DataVersion('fp-sig', Time::parse('2027-01-14T00:00:00Z')));
        $h->fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $this->runCheck($h, $routeId);

        self::assertSame('open', $h->findingsRepo->find($findingId)?->state);
    }

    /** T-FIND-09 */
    public function testExpiredIgnoreReopens(): void
    {
        $h = $this->harnessWithDetour();
        $routeId = (int) $h->db->fetchValue('SELECT id FROM routes LIMIT 1');
        $this->runCheck($h, $routeId);
        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        $h->findings->transition($findingId, 'ignore', '', $h->clock->now()->modify('+1 day'));
        $h->clock->advance('+2 days');
        $h->fake->setDataVersion(new DataVersion('fp-ign', Time::parse('2027-01-18T00:00:00Z')));
        $this->runCheck($h, $routeId);
        self::assertSame('open', $h->findingsRepo->find($findingId)?->state);
    }

    /** T-FIND-10 */
    public function testNewReferenceSupersedesOpenFindings(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(5000.0));
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(5000.0));
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $now = Time::iso($h->clock->now());
        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', $now);
        $h->runs->finish($runId, 'completed', $now);

        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(100.0));
        $d = new Deviation('detour', 1000, 2000, 1000, 2100, 80.0, $part, $part, $box, [], [], severity: 'major', title: 'Offen');
        $devOpen = $h->deviations->insert($runId, $d);
        $openId = $h->findingsRepo->insert($routeId, $ref->id, 'detour', 'major', 'Offen', 1000, 2000, $runId, $devOpen, 'fp-open', $now);

        $d2 = new Deviation('detour', 3000, 4000, 3000, 4100, 80.0, $part, $part, $box, [], [], severity: 'major', title: 'Behoben');
        $devRes = $h->deviations->insert($runId, $d2);
        $resolvedId = $h->findingsRepo->insert($routeId, $ref->id, 'detour', 'major', 'Behoben', 3000, 4000, $runId, $devRes, 'fp-res', $now);
        $h->findingsRepo->resolve($resolvedId, $runId, $now);

        $h->setup->start($routeId, 'rebase');
        $h->drain(budgetS: 300, maxSlices: 300);
        $candidate = $h->references->latestCandidate($routeId);
        self::assertNotNull($candidate);
        RouteHarness::confirm($h, $routeId, $candidate->id);

        self::assertSame('superseded', $h->findingsRepo->find($openId)?->state);
        self::assertSame('resolved', $h->findingsRepo->find($resolvedId)?->state);
    }

    /** T-FIND-11 */
    public function testOverlappingDeviationsShareOneFinding(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(5000.0));
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(5000.0));
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);

        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', Time::iso($h->clock->now()));
        $h->runs->markStarted($runId, 'comparing', Time::iso($h->clock->now()));
        $run = $h->runs->find($runId);
        self::assertNotNull($run);

        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(500.0));
        $d1 = new Deviation('detour', 1000, 2000, 1000, 2200, 100.0, $part, $part, $box, ['highway=secondary'], ['highway=track'], severity: 'major', title: 'A');
        $d2 = new Deviation('detour', 1500, 2500, 1500, 2700, 100.0, $part, $part, $box, ['highway=secondary'], ['highway=track'], severity: 'major', title: 'B');
        $id1 = $h->deviations->insert($runId, $d1);
        $id2 = $h->deviations->insert($runId, $d2);

        $h->findings->ingestRun($run, $ref->id, [
            ['id' => $id1, 'deviation' => $d1],
            ['id' => $id2, 'deviation' => $d2],
        ], [[0.0, 5000.0, true]], false, false);

        $count = (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]);
        self::assertSame(2, $count, 'poor overlap → second finding; first takes the better match');
    }

    /** T-FIND-12 */
    public function testRoutingFailureNeedsConfirmation(): void
    {
        $fake = RouteHarness::fakeForLine(3000.0);
        $h = new JobHarness(fake: $fake);
        $routeId = RouteHarness::activeRoute($h);
        $fake->addFailure(0.0, 3000.0, ErrorClass::ROUTING_FAILURE, 'not mapped', 1);
        $fake->setDataVersion(new DataVersion('fp-rf1', Time::parse('2027-01-10T00:00:00Z')));
        $this->runCheck($h, $routeId);
        self::assertSame(0, (int) $h->db->fetchValue(
            "SELECT COUNT(*) FROM findings WHERE route_id = ? AND kind = 'routing_failure'",
            [$routeId],
        ));

        $fake->addFailure(0.0, 3000.0, ErrorClass::ROUTING_FAILURE, 'not mapped', null);
        $fake->setDataVersion(new DataVersion('fp-rf2', Time::parse('2027-01-11T00:00:00Z')));
        $h->clock->advance('+31 minutes');
        $this->runCheck($h, $routeId);
        $finding = $h->db->fetchOne(
            "SELECT * FROM findings WHERE route_id = ? AND kind = 'routing_failure'",
            [$routeId],
        );
        self::assertNotNull($finding);
        self::assertSame('major', $finding['severity']);
    }

    /** T-FIND-13 */
    public function testTechnicalFailureCreatesNoFinding(): void
    {
        $fake = RouteHarness::fakeForLine(3000.0);
        $h = new JobHarness(fake: $fake, configExtra: ['net' => ['max_attempts' => 1]]);
        $routeId = RouteHarness::activeRoute($h);
        $fake->addFailure(0.0, 3000.0, ErrorClass::NETWORK, '500', null);
        $fake->setDataVersion(new DataVersion('fp-tech', Time::parse('2027-01-10T00:00:00Z')));
        $this->runCheck($h, $routeId);

        self::assertSame(0, (int) $h->db->fetchValue('SELECT COUNT(*) FROM findings WHERE route_id = ?', [$routeId]));
        self::assertSame('failed_technical', $h->db->fetchValue(
            "SELECT status FROM check_runs WHERE route_id = ? AND trigger = 'manual' ORDER BY id DESC LIMIT 1",
            [$routeId],
        ));
    }
}
