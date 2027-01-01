<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Routing\DataVersion;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use App\Tests\Support\TempDir;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Regression: finding detail page must render without touching removed FindingRecord fields. */
final class FindingShowPageTest extends TestCase
{
    private TempDir $shared;

    protected function setUp(): void
    {
        $this->shared = new TempDir();
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        $this->shared->remove();
    }

    public function testOpenDeviationFindingDetailPageRenders(): void
    {
        $dbPath = $this->shared->path . '/monitor.sqlite';
        $fake = RouteHarness::fakeForLine(5000.0);
        $h = new JobHarness(fake: $fake, sqlitePath: $dbPath);
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(5000.0));
        $fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 150.0), 'highway=track', false);
        $fake->setDataVersion(new DataVersion('fp-changed', Time::parse('2027-01-10T00:00:00Z')));
        $enqueue = $h->scheduler->enqueueManual($routeId, true);
        self::assertTrue($enqueue->ok(), $enqueue->message);
        $h->drain(budgetS: 300, maxSlices: 300);

        $findingId = (int) $h->db->fetchValue('SELECT id FROM findings WHERE route_id = ?', [$routeId]);
        self::assertGreaterThan(0, $findingId);
        $title = (string) $h->db->fetchValue('SELECT title FROM findings WHERE id = ?', [$findingId]);
        unset($h);

        $app = new TestApp([], [], $dbPath);
        $app->login();
        $response = $app->request('GET', '/findings/' . $findingId);
        self::assertSame(200, $response->status, $response->body);

        $body = $response->body;
        self::assertStringContainsString(e($title), $body);
        self::assertStringContainsString('id="finding-map"', $body);
        self::assertStringContainsString('OSM-Karte', $body);
        self::assertStringContainsString('Ignorieren', $body);
        self::assertStringContainsString('Erneut prüfen', $body);
        self::assertStringContainsString('Mögliche Ursachen', $body);
        self::assertStringContainsString('Ursache untersuchen', $body);
        self::assertStringNotContainsString('ignore_until', $body);
        self::assertStringNotContainsString('Ignorieren bis', $body);

        unset($app);
        gc_collect_cycles();
    }
}