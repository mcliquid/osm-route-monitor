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
        $setId = $h->references->current($routeId)?->waypointSetId;
        self::assertNotNull($setId);
        $full = Polyline::encode(GeoFactory::line(2000.0, 50.0));
        $partial = Polyline::encode(GeoFactory::line(2000.0, 30.0));

        $h->db->execute(
            "INSERT INTO check_runs (route_id, waypoint_set_id, trigger, status, queued_at, finished_at, geometry, summary)
             VALUES (?, ?, 'manual', 'completed', '2027-01-10T00:00:00Z', '2027-01-10T01:00:00Z', ?, ?)",
            [$routeId, $setId, $full, '{"partial":false,"coverage_complete":true}'],
        );
        $h->db->execute(
            "INSERT INTO check_runs (route_id, waypoint_set_id, trigger, status, queued_at, finished_at, geometry, summary)
             VALUES (?, ?, 'manual', 'completed', '2027-01-11T00:00:00Z', '2027-01-11T01:00:00Z', NULL, ?)",
            [$routeId, $setId, '{"partial":true,"coverage_complete":false}'],
        );
        $h->db->execute(
            "INSERT INTO check_runs (route_id, waypoint_set_id, trigger, status, queued_at, finished_at, geometry, summary)
             VALUES (?, ?, 'manual', 'completed', '2027-01-12T00:00:00Z', '2027-01-12T01:00:00Z', ?, ?)",
            [$routeId, $setId, $partial, '{"partial":true,"coverage_complete":false}'],
        );

        self::assertSame($full, $h->runs->latestGeometry($routeId));
    }

    /** AUDIT-002 / crash schedule: skipped run still updates schedule atomically. */
    public function testSkippedRunUpdatesSchedule(): void
    {
        $h = new JobHarness();
        $routeId = RouteHarness::activeRoute($h);
        $h->routes->setSchedule($routeId, null, '2020-01-01T00:00:00Z', null);

        self::assertSame(1, $h->scheduler->enqueueDue());
        $h->drain(budgetS: 60, maxSlices: 10);

        $after = $h->routes->find($routeId);
        self::assertNotNull($after);
        self::assertNotNull($after->lastRunId);
        $run = $h->runs->find((int) $after->lastRunId);
        self::assertNotNull($run);
        self::assertSame('skipped_unchanged', $run->status);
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
            if ($run->status === 'routing' && $h->chunks->forRun($runId) !== []) {
                break;
            }
            $h->setup->step($run, new Budget($h->clock, $deadline));
        }

        $h->db->execute(
            'CREATE TRIGGER IF NOT EXISTS audit_cut_chunks BEFORE INSERT ON check_chunks BEGIN SELECT RAISE(ABORT, \'cut\'); END',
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
        if ($stuck->status === 'routing' && $stuck->chunksTotal > 0 && $h->chunks->forRun($runId) === []) {
            self::fail('setup run stuck in routing without chunks');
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
        $h->drain(budgetS: 120, maxSlices: 30);
        $run = $h->runs->lastFinishedCheck($routeId);
        self::assertNotNull($run);
        self::assertSame($run->chunksDone, (new RunRepository($h->db))->find($run->id)?->chunksDone);
        if ($run->flag('coverage_complete')) {
            self::assertNotNull($run->geometry);
            self::assertNotNull(Polyline::decode((string) $run->geometry));
        }
    }
}