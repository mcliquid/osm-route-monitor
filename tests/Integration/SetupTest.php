<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\LatLon;
use App\Geo\Track;
use App\Routing\ErrorClass;
use App\Routing\FakeRoutingProvider;
use App\Support\Time;
use App\Support\ValidationException;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    /** T-SETUP-01 */
    public function testSetupProducesCandidateWithAllFields(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h);
        $refId = RouteHarness::setupCandidate($h, $routeId);
        $candidate = $h->references->find($refId);
        self::assertNotNull($candidate);
        self::assertSame('candidate', $candidate->status);
        self::assertNotSame('', $candidate->geometry);
        self::assertGreaterThan(0.0, $candidate->lengthM);
        self::assertNotEmpty($candidate->chunks);
        self::assertNotEmpty($candidate->waySegments);
        self::assertNotNull($candidate->engineVersion);
        self::assertSame('fastbike', $candidate->profile);
        self::assertSame('profile-hash-v1', $candidate->profileHash);
        self::assertSame('awaiting_confirmation', $h->routes->find($routeId)?->status);

        $run = $h->runs->latestSetup($routeId);
        self::assertNotNull($run);
        self::assertSame('completed', $run->status);
        self::assertLessThanOrEqual(3, $run->summaryInt('pass') + 1);
    }

    /** T-SETUP-02 */
    public function testConfirmWithoutCheckboxIsRejected(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h);
        $refId = RouteHarness::setupCandidate($h, $routeId);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('geprüft');
        $h->setup->confirm($routeId, $refId, false);
    }

    /** T-SETUP-03 */
    public function testConfirmActivatesRouteAndSchedulesNextCheck(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h);
        $first = RouteHarness::setupCandidate($h, $routeId);
        RouteHarness::confirm($h, $routeId, $first);

        // Second setup + confirm to exercise supersede.
        $h->setup->start($routeId, 'auto');
        $h->drain(budgetS: 300, maxSlices: 300);
        $second = $h->references->latestCandidate($routeId);
        self::assertNotNull($second);
        RouteHarness::confirm($h, $routeId, $second->id);

        $old = $h->references->find($first);
        self::assertSame('superseded', $old?->status);

        $route = $h->routes->find($routeId);
        self::assertNotNull($route);
        self::assertSame('active', $route->status);
        self::assertSame($second->id, $route->referenceId);
        self::assertNotNull($route->nextCheckAt);
        $next = Time::parse($route->nextCheckAt);
        $min = $h->clock->now()->modify('+7 days');
        $max = $h->clock->now()->modify('+7 days')->modify('+120 minutes');
        self::assertGreaterThanOrEqual($min->getTimestamp(), $next->getTimestamp());
        self::assertLessThanOrEqual($max->getTimestamp(), $next->getTimestamp());
    }

    /** T-SETUP-04 */
    public function testManualWaypointEditStartsFreshRouting(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(8000.0));
        $points = GeoFactory::line(8000.0);
        $routeId = RouteHarness::createDraft($h, $points);
        RouteHarness::setupCandidate($h, $routeId);
        $beforeRequests = count($h->fake->requests());

        $track = new Track($points);
        $manual = [
            ['lat' => $track->pointAt(0)->lat, 'lon' => $track->pointAt(0)->lon, 'locked' => true],
            ['lat' => $track->pointAt(2500)->lat, 'lon' => $track->pointAt(2500)->lon],
            ['lat' => $track->pointAt(5500)->lat, 'lon' => $track->pointAt(5500)->lon],
            ['lat' => $track->pointAt(8000)->lat, 'lon' => $track->pointAt(8000)->lon, 'locked' => true],
        ];
        // Nudge the middle point slightly along the track (still on GPX).
        $nudge = $track->pointAt(2600);
        $manual[1] = ['lat' => $nudge->lat, 'lon' => $nudge->lon];

        $h->setup->saveWaypoints($routeId, $manual);
        $h->drain(budgetS: 300, maxSlices: 300);

        $run = $h->runs->latestSetup($routeId);
        self::assertNotNull($run);
        self::assertSame('manual', $run->summaryString('mode'));
        self::assertGreaterThan($beforeRequests, count($h->fake->requests()));
        self::assertNotNull($h->references->latestCandidate($routeId));
    }

    /** T-SETUP-05 */
    public function testPersistentTransientFailuresMarkSetupFailed(): void
    {
        $fake = RouteHarness::fakeForLine(3000.0);
        $fake->addFailure(0.0, 3000.0, ErrorClass::NETWORK, 'down');
        $h = new JobHarness(fake: $fake, configExtra: ['net' => ['max_attempts' => 2]]);
        $routeId = RouteHarness::createDraft($h);
        $h->setup->start($routeId, 'auto');
        $h->drain(budgetS: 300, maxSlices: 100);

        self::assertSame('setup_failed', $h->routes->find($routeId)?->status);
        self::assertNull($h->references->latestCandidate($routeId));
        self::assertNull($h->references->current($routeId));
        self::assertSame('failed', $h->runs->latestSetup($routeId)?->status);
    }

    public function testConfiguredMaxAttemptsThreeCannotTriggerThirdRouterRequest(): void
    {
        $fake = RouteHarness::fakeForLine(3000.0);
        $fake->addFailure(0.0, 3000.0, ErrorClass::NETWORK, 'down');
        $h = new JobHarness(fake: $fake, netMaxAttemptsForRouting: 3);
        $routeId = RouteHarness::createDraft($h);
        $h->setup->start($routeId, 'auto');
        $h->drain(budgetS: 300, maxSlices: 100);

        self::assertLessThanOrEqual(2, count($fake->requests()), 'runtime cap must block a third BRouter request');
        self::assertSame('setup_failed', $h->routes->find($routeId)?->status);
    }

    /** T-SETUP-06 */
    public function testSecondSetupKeepsActiveReferenceUntilConfirmation(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::activeRoute($h);
        $active = $h->references->current($routeId);
        self::assertNotNull($active);

        $h->setup->start($routeId, 'auto');
        $h->drain(budgetS: 300, maxSlices: 300);

        self::assertSame($active->id, $h->references->current($routeId)?->id, 'confirmed reference stays until confirm');
        self::assertNotNull($h->references->latestCandidate($routeId));
        self::assertSame('active', $h->routes->find($routeId)?->status);
    }
}
