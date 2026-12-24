<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Track;
use App\Job\Budget;
use App\Ops\WorkerLock;
use App\Routing\FakeRoutingProvider;
use App\Support\FrozenClock;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use App\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class JobTest extends TestCase
{
    /** T-JOB-01 */
    public function testOnlyOneSliceAcquiresTheWorkerLock(): void
    {
        $tmp = new TempDir();
        $path = $tmp->path . '/worker.lock';
        $lock1 = new WorkerLock($path);
        $lock2 = new WorkerLock($path);

        self::assertTrue($lock1->tryAcquire());
        self::assertFalse($lock2->tryAcquire(), 'second caller must not enter while the lock is held');
        $lock1->release();
        self::assertTrue($lock2->tryAcquire());
        $lock2->release();
        $tmp->remove();
    }

    /** T-JOB-02 */
    public function testReleasedWorkerLockCanBeTakenAgain(): void
    {
        $tmp = new TempDir();
        $path = $tmp->path . '/worker2.lock';
        $lock = new WorkerLock($path);

        self::assertTrue($lock->tryAcquire());
        $lock->release();
        self::assertTrue($lock->tryAcquire());
        $lock->release();
        $tmp->remove();
    }

    /** T-JOB-03 */
    public function testBudgetLimitsRequestsPerSlice(): void
    {
        $fake = new FakeRoutingProvider(new Track(GeoFactory::line(25000.0)));
        $fake->setDataVersion(new \App\Routing\DataVersion('fp', Time::parse('2027-01-01T00:00:00Z')));
        $fake->setProfileHash('ph');
        $h = new JobHarness(fake: $fake, timeRequests: true, requestDurationS: 4.0, pauseS: 5.0);

        $routeId = RouteHarness::createDraft($h, GeoFactory::line(25000.0));
        $h->setup->start($routeId, 'auto');

        $before = count($h->fake->requests());
        $h->runner->runLocked(25);
        $after = count($h->fake->requests());

        self::assertLessThanOrEqual(1, $after - $before, 'SCOPE 4.2: one BRouter request per 25 s slice with 23 s reserve');
        self::assertGreaterThan(0, $after - $before);

        $h->drain(budgetS: 300, maxSlices: 500);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeId)?->status);
    }

    /** T-JOB-03b: backup waits while a setup run still needs routing (full 25 s slice for BRouter). */
    public function testMaintenanceDefersWhileRoutingIsPending(): void
    {
        $h = new JobHarness(
            configExtra: ['backup' => ['hour_local' => 0]],
            fake: RouteHarness::fakeForLine(3000.0),
        );
        $routeId = RouteHarness::createDraft($h);
        $h->setup->start($routeId, 'auto');

        for ($i = 0; $i < 10; $i++) {
            $run = $h->runs->nextInProgressExcept([]) ?? $h->runs->nextQueued();
            if ($run === null) {
                break;
            }
            if ($run->status === 'running' && $run->chunksDone < $run->chunksTotal) {
                break;
            }
            $h->setup->step($run, new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        }

        $backupDir = $h->tmp->path . DIRECTORY_SEPARATOR . 'backups';
        $today = $h->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $backupPath = $backupDir . DIRECTORY_SEPARATOR . 'app-' . $today . '.sqlite';
        self::assertFileDoesNotExist($backupPath);

        $before = count($h->fake->requests());
        $h->runner->runLocked(25);
        self::assertGreaterThan($before, count($h->fake->requests()), 'routing must start within the cron budget');
        self::assertFileDoesNotExist($backupPath, 'backup must not consume the slice while routing is pending');

        $idle = new JobHarness(configExtra: ['backup' => ['hour_local' => 0]], fake: RouteHarness::fakeForLine(3000.0));
        RouteHarness::createDraft($idle);
        $idle->runner->runLocked(25);
        $idleToday = $idle->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        self::assertFileExists($idle->tmp->path . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'app-' . $idleToday . '.sqlite');
    }

    /** T-JOB-04 */
    public function testCrashMidRequestLeavesChunkPendingWithRaisedAttempts(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h);
        $h->setup->start($routeId, 'auto');

        for ($i = 0; $i < 20; $i++) {
            $run = $h->runs->nextInProgressExcept([]) ?? $h->runs->nextQueued();
            if ($run === null) {
                break;
            }
            if ($run->status === 'running') {
                break;
            }
            $h->setup->step($run, new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        }

        $run = $h->runs->find($h->runs->latestSetup($routeId)?->id ?? 0);
        self::assertNotNull($run);
        self::assertSame('running', $run->status);

        $chunk = $h->chunks->nextRoutable($run->id, Time::iso($h->clock->now()));
        self::assertNotNull($chunk);
        $h->chunks->beginAttempt($chunk->id);
        $fresh = $h->chunks->forRun($run->id)[0];
        self::assertSame(1, $fresh->attempts);
        self::assertSame('open', $fresh->status);

        $h->drain(budgetS: 300, maxSlices: 200);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeId)?->status);
    }

    /** T-JOB-05 */
    public function testIdempotentSliceDoesNotDuplicateChunks(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);

        $h->scheduler->enqueueManual($routeId, true);
        $run = $h->runs->nextQueued();
        self::assertNotNull($run);

        $deadline = $h->clock->now()->modify('+120 seconds');
        $h->checks->step($run, new Budget($h->clock, $deadline));
        $run = $h->runs->find($run->id);
        self::assertNotNull($run);
        self::assertSame('running', $run->status);

        $chunksBefore = count($h->chunks->forRun($run->id));
        self::assertGreaterThan(0, $chunksBefore);

        $again = $h->checks->step($run, new Budget($h->clock, $deadline));
        self::assertNotNull($again);
        self::assertSame($chunksBefore, count($h->chunks->forRun($run->id)));

        $h->drain(budgetS: 300, maxSlices: 200);
        $pending = (int) $h->db->fetchValue(
            'SELECT COUNT(*) FROM findings WHERE last_seen_run_id = ? AND mail_pending = 1',
            [$run->id],
        );
        self::assertLessThanOrEqual(1, $pending, 'at most one mail_pending finding per finished check run');
    }
}