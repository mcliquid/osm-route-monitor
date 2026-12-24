<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Polyline;
use App\Job\Budget;
use App\Repository\RunRepository;
use App\Routing\DataVersion;
use App\Routing\ErrorClass;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests derived from Codex offline probes (AUDIT-001–004, 002, 020).
 */
final class AuditRegressionTest extends TestCase
{
    /** AUDIT-004 / fault.php partial check must not publish current GPX geometry. */
    public function testPartialCheckDoesNotExposeCurrentRoutingGeometry(): void
    {
        $h = new JobHarness();
        $routeId = RouteHarness::activeRoute($h);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $wp = $ref->waypointsJson;
        $full = Polyline::encode(GeoFactory::line(2000.0, 50.0));
        $partial = Polyline::encode(GeoFactory::line(2000.0, 30.0));

        $h->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, finished_at, summary)
             VALUES (?, ?, 'check', ?, 'manual', 'completed', '2027-01-10T00:00:00Z', '2027-01-10T01:00:00Z', ?)",
            [$routeId, $ref->id, $wp, json_encode(['partial' => false, 'coverage_complete' => true, 'geometry' => $full], JSON_THROW_ON_ERROR)],
        );
        $h->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, finished_at, summary)
             VALUES (?, ?, 'check', ?, 'manual', 'completed', '2027-01-11T00:00:00Z', '2027-01-11T01:00:00Z', ?)",
            [$routeId, $ref->id, $wp, '{"partial":true,"coverage_complete":false}'],
        );
        $h->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, finished_at, summary)
             VALUES (?, ?, 'check', ?, 'manual', 'completed', '2027-01-12T00:00:00Z', '2027-01-12T01:00:00Z', ?)",
            [$routeId, $ref->id, $wp, json_encode(['partial' => true, 'coverage_complete' => false, 'geometry' => $partial], JSON_THROW_ON_ERROR)],
        );

        self::assertSame($full, $h->runs->latestGeometry($routeId));
    }

    /**
     * AUDIT-002/003: compare publication is atomic — a failing INSERT on findings must not leave a completed run or schedule change.
     */
    public function testFailedFindingWriteRollsBackPublishedCheck(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $h->fake->addDetour(500.0, 1800.0, RouteHarness::detourNorth(500.0, 1800.0, 300.0));
        $h->scheduler->enqueueManual($routeId, true);
        $run = $h->runs->nextQueued();
        self::assertNotNull($run);
        $deadline = $h->clock->now()->modify('+600 seconds');
        for ($i = 0; $i < 100; $i++) {
            $run = $h->runs->find($run->id);
            self::assertNotNull($run);
            if ($run->status === 'running' && $run->phase() === 'compare') {
                break;
            }
            if (in_array($run->status, ['completed', 'failed', 'cancelled'], true)) {
                self::fail('Run finished before compare phase.');
            }
            $h->checks->step($run, new Budget($h->clock, $deadline));
        }
        $run = $h->runs->find($run->id);
        self::assertNotNull($run);
        self::assertSame('running', $run->status);
        self::assertSame('compare', $run->phase());

        $routeBefore = $h->routes->find($routeId);
        $nextBefore = $routeBefore?->nextCheckAt;
        $findingsBefore = $h->findingsRepo->countForRoute($routeId);

        $h->db->execute(
            'CREATE TRIGGER audit_block_findings BEFORE INSERT ON findings BEGIN SELECT RAISE(ABORT, \'block\'); END',
        );
        try {
            $h->checks->step($run, new Budget($h->clock, $deadline));
        } catch (\PDOException) {
            // expected
        } finally {
            $h->db->execute('DROP TRIGGER IF EXISTS audit_block_findings');
        }

        $after = $h->runs->find($run->id);
        self::assertNotNull($after);
        self::assertSame('running', $after->status);
        self::assertSame($findingsBefore, $h->findingsRepo->countForRoute($routeId));
        $routeAfter = $h->routes->find($routeId);
        self::assertSame($nextBefore, $routeAfter?->nextCheckAt);
        self::assertNull($routeAfter?->lastOkAt);
    }

    /** AUDIT-002 / schedule: completed check updates next_check_at (no skip after Block A). */
    public function testCompletedCheckUpdatesSchedule(): void
    {
        $h = new JobHarness();
        $routeId = RouteHarness::activeRoute($h);
        $h->routes->setSchedule($routeId, null, '2020-01-01T00:00:00Z');

        self::assertSame(1, $h->scheduler->enqueueDue());
        $h->drain(budgetS: 60, maxSlices: 10);

        $after = $h->routes->find($routeId);
        self::assertNotNull($after);
        self::assertNotNull($after->lastOkAt);
        $run = $h->runs->lastFinishedCheck($routeId);
        self::assertNotNull($run);
        self::assertSame('completed', $run->status);
        self::assertSame($after->lastOkAt, $run->finishedAt);
        self::assertNotNull($after->nextCheckAt);
    }

    /** AUDIT-001 / setupfail: pass switch remains consistent after simulated SQL fault on chunk write. */
    public function testSetupPassSwitchSurvivesChunkWriteFailure(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h, GeoFactory::line(3000.0));
        $runId = $h->setup->start($routeId, 'auto');
        $deadline = $h->clock->now()->modify('+300 seconds');

        for ($i = 0; $i < 30; $i++) {
            $run = $h->runs->find($runId);
            self::assertNotNull($run);
            if ($run->status === 'running' && $h->chunks->forRun($runId) !== []) {
                break;
            }
            $h->setup->step($run, new Budget($h->clock, $deadline));
        }

        $h->db->execute(
            'CREATE TRIGGER IF NOT EXISTS audit_cut_chunks BEFORE INSERT ON run_chunks BEGIN SELECT RAISE(ABORT, \'cut\'); END',
        );

        $run = $h->runs->find($runId);
        self::assertNotNull($run);
        try {
            $h->setup->step($run, new Budget($h->clock, $deadline));
        } catch (\PDOException) {
            // expected during nextPass chunk insert
        }
        $h->db->execute('DROP TRIGGER IF EXISTS audit_cut_chunks');

        $stuck = $h->runs->find($runId);
        self::assertNotNull($stuck);
        if ($stuck->status === 'running' && $stuck->chunksTotal > 0 && $h->chunks->forRun($runId) === []) {
            self::fail('setup run stuck in running without chunks');
        }

        $routeId2 = RouteHarness::createDraft($h, GeoFactory::line(2500.0));
        $h->setup->start($routeId2, 'auto');
        $h->drain(budgetS: 300, maxSlices: 200);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeId2)?->status);
    }

    /** AUDIT-020: chunk_done counts follow markDone. */
    public function testChunkDoneCountMatchesDatabase(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 300, maxSlices: 200);
        $run = $h->runs->lastFinishedCheck($routeId);
        self::assertNotNull($run);
        self::assertSame($run->chunksDone, (new RunRepository($h->db))->find($run->id)?->chunksDone);
        if ($run->flag('coverage_complete')) {
            self::assertNotNull($run->geometry());
            self::assertNotNull(Polyline::decode((string) $run->geometry()));
        }
    }

    /** AUDIT-006 / geo.php closed loop: middle waypoint keeps forward position on the track. */
    public function testClosedLoopManualWaypoints(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine());
        $loop = GeoFactory::loop(10_000.0);
        $loop[count($loop) - 1] = $loop[0];
        $routeId = RouteHarness::createDraft($h, $loop);
        $runId = $h->setup->saveWaypoints($routeId, [
            ['lat' => $loop[0]->lat, 'lon' => $loop[0]->lon],
            ['lat' => $loop[500]->lat, 'lon' => $loop[500]->lon],
            ['lat' => $loop[0]->lat, 'lon' => $loop[0]->lon],
        ]);
        $run = $h->runs->find($runId);
        self::assertNotNull($run);
        $set = $h->waypointSets->findForRun($runId);
        $positions = array_map(static fn ($w): float => $w->gpxPosM, $set->plan->waypoints);
        self::assertEqualsWithDelta(0.0, $positions[0], 1.0);
        self::assertGreaterThan(2000.0, $positions[1]);
        self::assertLessThan(8000.0, $positions[1]);
        self::assertGreaterThan(9000.0, $positions[2]);
    }

    /** AUDIT-003 / cancel.php: routing_failure must not expose a „current“ download geometry. */
    public function testRoutingFailureDoesNotPublishCurrentRoutingGeometry(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine());
        $routeId = RouteHarness::activeRoute($h);
        $h->fake->addFailure(500.0, 1500.0, ErrorClass::ROUTING_FAILURE);
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 120, maxSlices: 30);
        $download = $h->routeService->download($h->routes->find($routeId), 'current');
        self::assertTrue($download === null || $download === '');
    }

    /** AUDIT-017: „seen“ updates last_seen_run_id only, not the deviation snapshot on the finding. */
    public function testTouchSeenPreservesLatestDeviation(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $h->fake->addDetour(500.0, 1800.0, RouteHarness::detourNorth(500.0, 1800.0, 300.0));
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 120, maxSlices: 30);
        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        $geomBefore = $h->db->fetchValue('SELECT cur_geometry FROM findings WHERE id = ?', [$findingId]);
        self::assertNotSame('', $geomBefore);

        $h->clock->advance('+31 minutes');
        $h->fake->setDataVersion(new DataVersion('fp-same', Time::parse('2027-01-16T00:00:00Z')));
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 120, maxSlices: 30);
        $row = $h->db->fetchOne('SELECT cur_geometry, last_seen_run_id FROM findings WHERE id = ?', [$findingId]);
        self::assertSame($geomBefore, $row['cur_geometry'] ?? null);
        $lastRun = $h->runs->lastFinishedCheck($routeId);
        self::assertNotNull($lastRun);
        self::assertSame((int) $lastRun->id, (int) ($row['last_seen_run_id'] ?? 0));
    }
}