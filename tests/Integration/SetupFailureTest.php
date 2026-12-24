<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Job\RunLimits;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

/** Setup must not block the worker after SQLite errors at finalize. */
final class SetupFailureTest extends TestCase
{
    public function testSqliteFailureAtFinalizeFailsSetupAndAllowsAnotherRoute(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $h->db->exec(
            'CREATE TRIGGER trg_setup_finalize_fail BEFORE INSERT ON reference_routes
             WHEN NEW.status = \'candidate\' BEGIN SELECT RAISE(FAIL, \'setup boom\'); END',
        );

        $routeA = RouteHarness::createDraft($h, GeoFactory::line(3000.0), 'Route A');
        $h->setup->start($routeA, 'auto');
        for ($i = 0; $i < 20 && $h->runs->find($h->runs->latestSetup($routeA)?->id ?? 0)?->status !== 'failed'; $i++) {
            $h->drain(budgetS: 120, maxSlices: 50);
        }

        $runA = $h->runs->latestSetup($routeA);
        self::assertNotNull($runA);
        self::assertSame('failed', $runA->status);
        self::assertSame('setup_failed', $h->routes->find($routeA)?->status);
        $failedRun = $h->runs->find($runA->id);
        self::assertNotNull($failedRun);
        self::assertGreaterThanOrEqual(RunLimits::LOCAL_STEP_ATTEMPTS, $failedRun->localAttempts);

        $h->db->exec('DROP TRIGGER IF EXISTS trg_setup_finalize_fail');

        $routeB = RouteHarness::createDraft($h, GeoFactory::line(3000.0), 'Route B');
        $refB = RouteHarness::setupCandidate($h, $routeB);
        self::assertGreaterThan(0, $refB);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeB)?->status);
    }
}