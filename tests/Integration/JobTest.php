<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Db\Database;
use App\Db\Migrator;
use App\Geo\Track;
use App\Job\Lease;
use App\Repository\LockRepository;
use App\Routing\ErrorClass;
use App\Routing\FakeRoutingProvider;
use App\Support\FrozenClock;
use App\Support\SeededRandom;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use App\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class JobTest extends TestCase
{
    /** T-JOB-01 */
    public function testOnlyOneSliceAcquiresTheWorkerLease(): void
    {
        $tmp = new TempDir();
        $path = $tmp->path . '/lease.sqlite';
        $clock = new FrozenClock('2027-01-15T12:00:00Z');
        $db1 = Database::open($path);
        (new Migrator($db1, dirname(__DIR__, 2) . '/migrations', $clock))->migrate();
        $db2 = Database::open($path);

        $lease1 = new Lease(new LockRepository($db1), $clock, new SeededRandom(1), 90);
        $lease2 = new Lease(new LockRepository($db2), $clock, new SeededRandom(2), 90);

        self::assertTrue($lease1->acquire());
        self::assertFalse($lease2->acquire(), 'second connection must not steal a live lease');
        $lease1->release();
        self::assertTrue($lease2->acquire());
        $lease2->release();
        unset($lease1, $lease2, $db1, $db2);
        $tmp->remove();
    }

    /** T-JOB-02 */
    public function testExpiredLeaseCanBeTakenOver(): void
    {
        $tmp = new TempDir();
        $path = $tmp->path . '/lease2.sqlite';
        $clock = new FrozenClock('2027-01-15T12:00:00Z');
        $db1 = Database::open($path);
        (new Migrator($db1, dirname(__DIR__, 2) . '/migrations', $clock))->migrate();
        $db2 = Database::open($path);

        $lease1 = new Lease(new LockRepository($db1), $clock, new SeededRandom(1), 30);
        $lease2 = new Lease(new LockRepository($db2), $clock, new SeededRandom(2), 30);

        self::assertTrue($lease1->acquire());
        $clock->advance('+31 seconds');
        self::assertTrue($lease2->acquire(), 'expired lease is taken over');
        self::assertFalse($lease1->renew(), 'former owner lost the lease');
        $lease2->release();
        unset($lease1, $lease2, $db1, $db2);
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
        $h->runner->runLocked(20);
        $after = count($h->fake->requests());

        self::assertLessThanOrEqual(2, $after - $before, 'max 2 timed requests in a 20 s slice');
        self::assertGreaterThan(0, $after - $before);

        $h->drain(budgetS: 300, maxSlices: 500);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeId)?->status);
    }

    /** T-JOB-04 */
    public function testCrashMidRequestLeavesChunkPendingWithRaisedAttempts(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h);
        $h->setup->start($routeId, 'auto');

        // Advance into routing with at least one pending chunk.
        for ($i = 0; $i < 20; $i++) {
            $run = $h->runs->nextInProgressExcept([]) ?? $h->runs->nextQueued();
            if ($run === null) {
                break;
            }
            if ($run->status === 'routing') {
                break;
            }
            $h->setup->step($run, new \App\Job\Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        }

        $run = $h->runs->find($h->runs->latestSetup($routeId)?->id ?? 0);
        self::assertNotNull($run);
        self::assertSame('routing', $run->status);

        $chunk = $h->chunks->nextRoutable($run->id, Time::iso($h->clock->now()));
        self::assertNotNull($chunk);
        $h->chunks->beginAttempt($chunk->id);
        $fresh = $h->chunks->forRun($run->id)[0];
        self::assertSame(1, $fresh->attempts);
        self::assertSame('pending', $fresh->status);

        // Next slice continues the same chunk (attempts already counted).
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
        $h->checks->step($run, new \App\Job\Budget($h->clock, $deadline)); // queued → probing
        $run = $h->runs->find($run->id);
        self::assertNotNull($run);
        $h->checks->step($run, new \App\Job\Budget($h->clock, $deadline)); // probing → routing
        $run = $h->runs->find($run->id);
        self::assertNotNull($run);

        $chunksBefore = count($h->chunks->forRun($run->id));
        self::assertGreaterThan(0, $chunksBefore);

        // Re-enter probing path must not recreate chunks: status is already routing.
        $again = $h->checks->step($run, new \App\Job\Budget($h->clock, $deadline));
        self::assertNotNull($again);
        self::assertSame($chunksBefore, count($h->chunks->forRun($run->id)));

        $h->drain(budgetS: 300, maxSlices: 200);
        $events = $h->db->fetchAll('SELECT id FROM finding_events WHERE run_id = ?', [$run->id]);
        $ids = array_column($events, 'id');
        self::assertSame($ids, array_values(array_unique($ids)));
    }
}
