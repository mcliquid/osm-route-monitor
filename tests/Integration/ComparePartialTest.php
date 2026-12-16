<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Routing\DataVersion;
use App\Routing\ErrorClass;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

/** T-CMP-19 */
final class ComparePartialTest extends TestCase
{
    public function testFailedTransientChunkLeavesFindingsUntouched(): void
    {
        $fake = RouteHarness::fakeForLine(25000.0);
        $h = new JobHarness(fake: $fake, configExtra: ['net' => ['max_attempts' => 1]]);
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(25000.0));

        // First full check with a detour in an early chunk → finding.
        $fake->addDetour(2000.0, 3500.0, RouteHarness::detourNorth(2000.0, 3500.0, 150.0), 'highway=track');
        $fake->setDataVersion(new DataVersion('fp-1', Time::parse('2027-01-10T00:00:00Z')));
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 400, maxSlices: 400);

        $finding = $h->db->fetchOne('SELECT * FROM findings WHERE route_id = ?', [$routeId]);
        self::assertNotNull($finding);
        $stateBefore = $finding['state'];
        $updatedBefore = $finding['updated_at'];

        // Next run: clear detour but fail a later chunk (partial) — finding must stay.
        $fake->reset();
        $fake->addFailure(18000.0, 25000.0, ErrorClass::NETWORK, 'timeout', null);
        $fake->setDataVersion(new DataVersion('fp-2', Time::parse('2027-01-11T00:00:00Z')));
        $fake->setProfileHash('profile-hash-v1');
        $h->clock->advance('+31 minutes');
        $h->scheduler->enqueueManual($routeId, true);
        $h->drain(budgetS: 400, maxSlices: 400);

        $run = $h->db->fetchOne(
            "SELECT id, status, summary FROM check_runs WHERE route_id = ? AND trigger = 'manual' ORDER BY id DESC LIMIT 1",
            [$routeId],
        );
        self::assertNotNull($run);
        $chunks = $h->chunks->statusCounts((int) $run['id']);
        self::assertGreaterThan(0, $chunks['failed_transient'] ?? 0, 'at least one chunk must stay failed_transient');

        $after = $h->findingsRepo->find((int) $finding['id']);
        self::assertNotNull($after);
        self::assertSame($stateBefore, $after->state);
        self::assertNotSame('resolved', $after->state);
        self::assertSame($updatedBefore, $after->updatedAt);
    }
}
