<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Track;
use App\Geo\Xy;
use App\Routing\DataVersion;
use App\Routing\FakeRoutingProvider;
use App\Support\Time;

/**
 * Shared helpers to create routes, finish setup and confirm references in domain tests.
 */
final class RouteHarness
{
    public static function fakeForLine(float $lengthM = 3000.0, string $fingerprint = 'fp-v1'): FakeRoutingProvider
    {
        $fake = new FakeRoutingProvider(new Track(GeoFactory::line($lengthM)));
        $fake->setDataVersion(new DataVersion($fingerprint, Time::parse('2027-01-01T00:00:00Z')));
        $fake->setProfileHash('profile-hash-v1');

        return $fake;
    }

    public static function fakeForPoints(array $points, string $fingerprint = 'fp-v1'): FakeRoutingProvider
    {
        $fake = new FakeRoutingProvider(new Track($points));
        $fake->setDataVersion(new DataVersion($fingerprint, Time::parse('2027-01-01T00:00:00Z')));
        $fake->setProfileHash('profile-hash-v1');

        return $fake;
    }

    /** @param list<LatLon>|null $points */
    public static function createDraft(JobHarness $h, ?array $points = null, string $name = 'Testroute', int $intervalDays = 7): int
    {
        $points ??= GeoFactory::line(3000.0);
        $gpx = GeoFactory::gpx11([$points], $name);

        return $h->routeService->create($name, '', 'fastbike', $intervalDays, $gpx, 'test.gpx')->id;
    }

    /** Runs setup to completion and returns the candidate reference id. */
    public static function setupCandidate(JobHarness $h, int $routeId, string $mode = 'auto'): int
    {
        $h->setup->start($routeId, $mode);
        $h->drain(budgetS: 300, maxSlices: 500);
        $candidate = $h->references->latestCandidate($routeId);
        if ($candidate === null) {
            $route = $h->routes->find($routeId);
            throw new \RuntimeException('Setup did not produce a candidate for route ' . $routeId
                . ' (status=' . ($route?->status ?? '?') . ')');
        }

        return $candidate->id;
    }

    public static function confirm(JobHarness $h, int $routeId, ?int $referenceId = null): int
    {
        $referenceId ??= $h->references->latestCandidate($routeId)?->id;
        if ($referenceId === null) {
            throw new \RuntimeException('No candidate to confirm.');
        }
        $h->setup->confirm($routeId, $referenceId, true);

        return $referenceId;
    }

    /** Draft → setup → confirm → active. */
    public static function activeRoute(JobHarness $h, ?array $points = null, string $name = 'Aktive Route'): int
    {
        $id = self::createDraft($h, $points, $name);
        self::setupCandidate($h, $id);
        self::confirm($h, $id);

        return $id;
    }

    /** Detour polyline north of a base segment (metres along base). */
    public static function detourNorth(float $fromM, float $toM, float $northM = 120.0): array
    {
        $base = new Track(GeoFactory::line(max($toM + 1000.0, 5000.0)));
        $projection = GeoFactory::projection();
        $points = [];
        foreach ([[$fromM, 0.0], [($fromM + $toM) / 2, $northM], [$toM, 0.0]] as [$position, $offset]) {
            $xy = $projection->toXy($base->pointAt($position));
            $points[] = $projection->toLatLon(new Xy($xy->x, $xy->y + $offset));
        }

        return $points;
    }

    public static function encodedLine(float $lengthM = 3000.0): string
    {
        return Polyline::encode(GeoFactory::line($lengthM));
    }
}
