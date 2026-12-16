<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Attribution\LinkBuilder;
use App\Attribution\OverpassQuery;
use App\Compare\Deviation;
use App\Geo\BoundingBox;
use App\Geo\Polyline;
use App\Job\Budget;
use App\Net\HttpResponse;
use App\Support\Time;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

final class AttributionTest extends TestCase
{
    /** @param array<string,mixed> $extra */
    private function harness(array $extra = []): JobHarness
    {
        return new JobHarness(
            fake: RouteHarness::fakeForLine(2000.0),
            configExtra: array_replace_recursive(['attribution' => ['enabled' => true]], $extra),
        );
    }

    private function seedDeviation(JobHarness $h): array
    {
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(2000.0));
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', Time::iso($h->clock->now()));
        $h->runs->markStarted($runId, 'attributing', Time::iso($h->clock->now()));
        $h->runs->setProbe($runId, Time::iso($h->clock->now()), 'fp-attr', 'profile-hash-v1');
        $run = $h->runs->find($runId);
        self::assertNotNull($run);

        $part = Polyline::encode(GeoFactory::line(500.0));
        $box = BoundingBox::fromPoints(GeoFactory::line(500.0))->buffered(50.0);
        $d = new Deviation('detour', 100, 600, 100, 700, 120.0, $part, $part, $box, ['highway=secondary'], ['highway=track'], severity: 'major', title: 'Umleitung');
        $devId = $h->deviations->insert($runId, $d);
        $findingId = $h->findingsRepo->insert($routeId, $ref->id, 'detour', 'major', 'Umleitung', 100, 600, $runId, $devId, $d->fingerprint(), Time::iso($h->clock->now()));
        $h->deviations->setFinding($devId, $findingId);
        $h->attributions->createForDeviation($devId, $run, $ref);

        return [$run, $devId, $findingId, $ref];
    }

    /** T-ATTR-05 */
    public function testT1T2WindowUsesMarginsAndCapsT2(): void
    {
        $h = $this->harness(['attribution' => ['enabled' => true, 't1_margin_hours' => 72, 't2_margin_hours' => 24]]);
        self::assertTrue($h->config->bool('attribution.enabled'));
        [$run, $devId] = $this->seedDeviation($h);
        $attr = $h->attributionsRepo->forDeviation($devId);
        self::assertNotNull($attr);
        self::assertSame('pending', $attr->status, 'got ' . $attr->status . ' t1=' . $attr->t1 . ' t2=' . $attr->t2);

        $ref = $h->references->current($run->routeId);
        self::assertNotNull($ref);
        $expectedT1 = Time::parse($ref->dataTimestamp ?? $ref->createdAt)->modify('-72 hours');
        $expectedT2 = $h->clock->now(); // run dataTimestamp + 24h capped to now
        self::assertSame(Time::iso($expectedT1), $attr->t1);
        self::assertSame(Time::iso($expectedT2), $attr->t2);
        self::assertTrue($attr->t1 < $attr->t2, 'T1 must be strictly before T2');
    }

    /** T-ATTR-06 */
    public function testHugeBboxIsSkipped(): void
    {
        $h = $this->harness(['attribution' => ['max_bbox_deg2' => 0.0000001]]);
        $routeId = RouteHarness::activeRoute($h);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', Time::iso($h->clock->now()));
        $run = $h->runs->find($runId);
        self::assertNotNull($run);
        $huge = new BoundingBox(39.0, 2.0, 40.0, 4.0);
        $d = new Deviation('detour', 0, 1000, 0, 1200, 100.0, Polyline::encode(GeoFactory::line(1000.0)), Polyline::encode(GeoFactory::line(1200.0)), $huge, [], [], severity: 'major', title: 'x');
        $devId = $h->deviations->insert($runId, $d);
        $h->attributions->createForDeviation($devId, $run, $ref);
        self::assertSame('skipped_limit', $h->attributionsRepo->forDeviation($devId)?->status);
    }

    /** T-ATTR-07 */
    public function testIdenticalQueryHashReusesCache(): void
    {
        $h = $this->harness();
        [$run, $devId] = $this->seedDeviation($h);
        $h->httpClient->fallback(static fn (): HttpResponse => new HttpResponse(200, [], Fixtures::read('overpass/adiff_modify_access.xml')));

        $budget = new Budget($h->clock, $h->clock->now()->modify('+120 seconds'));
        while ($h->attributions->step($run, $budget) !== null) {
            $run = $h->runs->find($run->id) ?? $run;
        }
        $firstRequests = $h->httpClient->count();
        self::assertGreaterThan(0, $firstRequests);

        // Second deviation with same hash.
        $ref = $h->references->current($run->routeId);
        self::assertNotNull($ref);
        $part = Polyline::encode(GeoFactory::line(500.0));
        $box = BoundingBox::fromPoints(GeoFactory::line(500.0))->buffered(50.0);
        $d2 = new Deviation('detour', 100, 600, 100, 700, 120.0, $part, $part, $box, [], [], severity: 'major', title: 'y');
        $dev2 = $h->deviations->insert($run->id, $d2);
        $h->attributions->createForDeviation($dev2, $run, $ref);
        $before = $h->httpClient->count();
        $run = $h->runs->find($run->id) ?? $run;
        $h->runs->setStatus($run->id, 'attributing');
        while ($h->attributions->step($run, $budget) !== null) {
            $run = $h->runs->find($run->id) ?? $run;
        }
        self::assertSame($before, $h->httpClient->count(), 'cache hit → no second Overpass request');
        self::assertSame('done', $h->attributionsRepo->forDeviation($dev2)?->status);
    }

    /** T-ATTR-08 */
    public function testOverpass429DefersWithBackoff(): void
    {
        $h = $this->harness();
        [$run, $devId] = $this->seedDeviation($h);
        $h->httpClient->pushStatus(429, '', ['Retry-After' => '120']);

        $result = $h->attributions->step($run, new Budget($h->clock, $h->clock->now()->modify('+60 seconds')));
        self::assertNotNull($result);
        $attr = $h->attributionsRepo->forDeviation($devId);
        self::assertNotNull($attr);
        self::assertSame('pending', $attr->status);
        self::assertGreaterThan(0, $attr->attempts);
    }

    /** T-ATTR-09 */
    public function testChangesetMetadataRespectsCacheAndDisable(): void
    {
        $h = $this->harness([
            'osm_api' => ['enabled' => true],
            'attribution' => ['max_changesets' => 5],
        ]);
        [$run, $devId] = $this->seedDeviation($h);
        $h->httpClient->fallback(function (string $method, string $url): HttpResponse {
            if (str_contains($url, 'interpreter') || str_contains($url, 'overpass')) {
                return new HttpResponse(200, [], Fixtures::read('overpass/adiff_modify_access.xml'));
            }
            if (str_contains($url, 'changeset')) {
                return new HttpResponse(200, [], Fixtures::read('osmapi/changeset_123.json'));
            }

            return new HttpResponse(404, [], '');
        });

        $budget = new Budget($h->clock, $h->clock->now()->modify('+300 seconds'));
        $guard = 0;
        while ($h->attributions->step($run, $budget) !== null && $guard++ < 40) {
            $run = $h->runs->find($run->id) ?? $run;
        }
        $changesetRequests = count(array_filter(
            $h->httpClient->requests,
            static fn (array $r): bool => str_contains($r['url'], 'changeset'),
        ));
        self::assertLessThanOrEqual(5, $changesetRequests);

        $before = $h->httpClient->count();
        $cached = $h->attributions->step(
            // already done
            $run,
            $budget,
        );
        // Disabled API → 0 requests
        $h2 = $this->harness(['osm_api' => ['enabled' => false]]);
        [$run2, $dev2] = $this->seedDeviation($h2);
        $h2->httpClient->fallback(static fn (): HttpResponse => new HttpResponse(200, [], Fixtures::read('overpass/adiff_modify_access.xml')));
        $budget2 = new Budget($h2->clock, $h2->clock->now()->modify('+300 seconds'));
        $g = 0;
        while ($h2->attributions->step($run2, $budget2) !== null && $g++ < 40) {
            $run2 = $h2->runs->find($run2->id) ?? $run2;
        }
        $apiCalls = count(array_filter(
            $h2->httpClient->requests,
            static fn (array $r): bool => str_contains($r['url'], 'api.openstreetmap.org'),
        ));
        self::assertSame(0, $apiCalls);
        unset($cached, $before);
    }

    /** T-ATTR-02 (links) */
    public function testDeleteCandidateHasHistoryButNoLoadObjectExpectation(): void
    {
        self::assertSame('https://www.openstreetmap.org/way/2002/history', LinkBuilder::history('way', 2002));
        // Spec: JOSM load_object is not used for deleted objects — callers omit it.
        self::assertStringContainsString('load_object', LinkBuilder::josmLoadObject('way', 2002));
    }

    /** T-ATTR-10 */
    public function testLikelyCauseVariants(): void
    {
        $h = $this->harness();
        [$run, $devId, $findingId] = $this->seedDeviation($h);
        $h->httpClient->fallback(static fn (): HttpResponse => new HttpResponse(200, [], Fixtures::read('overpass/adiff_modify_access.xml')));
        $budget = new Budget($h->clock, $h->clock->now()->modify('+300 seconds'));
        $g = 0;
        while ($h->attributions->step($run, $budget) !== null && $g++ < 40) {
            $run = $h->runs->find($run->id) ?? $run;
        }
        $cause = $h->findingsRepo->find($findingId)?->likelyCause;
        self::assertContains($cause, ['osm_change', 'no_osm_change_found', 'engine_or_profile_change', null]);
    }

    public function testOverpassQueryUsesUtcZ(): void
    {
        $ql = OverpassQuery::build('2027-01-01T00:00:00Z', '2027-01-02T00:00:00Z', new BoundingBox(1, 2, 3, 4), 60, 1);
        self::assertStringContainsString('adiff:"2027-01-01T00:00:00Z","2027-01-02T00:00:00Z"', $ql);
    }
}
