<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Attribution\CauseResult;
use App\Db\Database;
use App\Net\HttpResponse;
use App\Db\Migrator;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Net\PoliteHttp;
use App\Net\UsageLimiter;
use App\Repository\ApiUsageRepository;
use App\Repository\FindingRepository;
use App\Repository\MetaRepository;
use App\Support\FrozenClock;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class CauseInvestigationTest extends TestCase
{
    private function app(): TestApp
    {
        $app = new TestApp();
        $app->login();

        return $app;
    }

    /**
     * @param array<string,mixed> $priorSummary
     */
    private function seedFinding(TestApp $app, array $priorSummary, string $refGeom, string $curGeom): int
    {
        $routeId = DbFixtures::insertRoute($app->db);
        $refId = DbFixtures::insertReference($app->db, $routeId, '[]', 'confirmed', '2027-01-01T00:00:00Z');
        $app->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
             VALUES (?, ?, 'setup', '[]', 'setup', 'completed', '2027-01-05T00:00:00Z', '2027-01-05T00:00:00Z', '2027-01-05T01:00:00Z', ?)",
            [$routeId, $refId, json_encode(['coverage_complete' => true], JSON_THROW_ON_ERROR)],
        );
        $refRunId = $app->db->lastInsertId();
        $app->db->execute('UPDATE reference_routes SET created_run_id = ? WHERE id = ?', [$refRunId, $refId]);
        $app->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
             VALUES (?, ?, 'check', '[]', 'manual', 'completed', '2027-01-08T00:00:00Z', '2027-01-08T00:00:00Z', '2027-01-08T01:00:00Z', ?)",
            [$routeId, $refId, json_encode($priorSummary, JSON_THROW_ON_ERROR)],
        );
        $app->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
             VALUES (?, ?, 'check', '[]', 'manual', 'completed', '2027-01-10T12:00:00Z', '2027-01-10T12:00:00Z', '2027-01-10T13:00:00Z', ?)",
            [$routeId, $refId, json_encode(['coverage_complete' => true], JSON_THROW_ON_ERROR)],
        );
        $discoverId = $app->db->lastInsertId();
        $app->db->execute(
            'INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m,
                ref_geometry, cur_geometry, fingerprint, first_run_id, last_seen_run_id, created_at, updated_at)
             VALUES (?, ?, \'detour\', \'open\', \'minor\', \'t\', 0, 1, ?, ?, \'fp\', ?, ?, ?, ?)',
            [$routeId, $refId, $refGeom, $curGeom, $discoverId, $discoverId, '2027-01-10T13:00:00Z', '2027-01-10T13:00:00Z'],
        );

        return $app->db->lastInsertId();
    }

    private function postCause(TestApp $app, int $findingId, ?string $overpassBody, ?string $osmBody = null): void
    {
        if ($overpassBody !== null) {
            $app->httpClient->pushStatus(200, $overpassBody);
        } else {
            $app->httpClient->pushStatus(500, 'err');
        }
        if ($osmBody !== null) {
            $app->httpClient->pushStatus(200, $osmBody);
        }
        $response = $app->postWithCsrf('/findings/' . $findingId . '/cause', []);
        self::assertSame(303, $response->status);
    }

  private function causeJson(TestApp $app, int $findingId): ?array
    {
        $json = $app->db->fetchValue('SELECT cause FROM findings WHERE id = ?', [$findingId]);

        return CauseResult::decode(is_string($json) ? $json : null);
    }

    private function lineGeom(): string
    {
        return Polyline::encode([new LatLon(39.6, 2.9), new LatLon(39.6018, 2.9)]);
    }

    public function testPostWithValidEmptyAdiffStoresEmpty(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = '<?xml version="1.0"?><osm version="0.6" generator="test"></osm>';
        $this->postCause($app, $id, $xml, '{"changesets":[]}');
        $cause = $this->causeJson($app, $id);
        self::assertSame(CauseResult::STATUS_EMPTY, $cause['status'] ?? '');
        self::assertSame(1, $app->httpClient->count());
    }

    public function testDirectWayOutsideActionFailsViaPost(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = '<?xml version="1.0"?><osm version="0.6"><way id="1" version="1"/></osm>';
        $this->postCause($app, $id, $xml);
        self::assertNull($this->causeJson($app, $id));
        self::assertSame(1, $app->httpClient->count());
    }

    public function testIncompleteModifyFailsViaPost(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = '<?xml version="1.0"?><osm version="0.6"><action type="modify"><old><way id="1" version="1"/></old></action></osm>';
        $this->postCause($app, $id, $xml);
        self::assertNull($this->causeJson($app, $id));
    }

    public function testTruncatedXmlFailsViaPost(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $this->postCause($app, $id, '<?xml version="1.0"?><osm version="0.6"><action type="modify">');
        self::assertNull($this->causeJson($app, $id));
    }

    public function testVersionGapDoesNotAssignLastChangesetAndUsesTwoRequests(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = <<<'XML'
<?xml version="1.0"?><osm version="0.6">
<action type="modify">
<old><way id="1001" version="3"><nd lat="39.600000" lon="2.900000"/><tag k="highway" v="secondary"/><tag k="access" v="yes"/></way></old>
<new><way id="1001" version="5" changeset="999"><nd lat="39.600000" lon="2.900000"/><tag k="highway" v="secondary"/><tag k="access" v="no"/></way></new>
</action>
</osm>
XML;
        $this->postCause($app, $id, $xml, '{"changesets":[]}');
        $cause = $this->causeJson($app, $id);
        self::assertSame(CauseResult::STATUS_OK, $cause['status'] ?? '');
        $item = $cause['items'][0];
        self::assertTrue($item['version_gap']);
        self::assertNull($item['changeset_id']);
        self::assertNotEmpty($item['tag_changes']);
        self::assertSame(1, $app->httpClient->count());
    }

    public function testRestrictionMemberOnlyChangeProducesCandidate(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = <<<'XML'
<?xml version="1.0"?><osm version="0.6">
<action type="modify">
<old><relation id="4004" version="2" changeset="10">
<tag k="type" v="restriction"/><tag k="restriction" v="no_left_turn"/>
<member type="way" ref="100" role="from"/><member type="way" ref="200" role="to"/>
</relation></old>
<new><relation id="4004" version="3" changeset="11">
<tag k="type" v="restriction"/><tag k="restriction" v="no_left_turn"/>
<member type="way" ref="100" role="from"/><member type="way" ref="201" role="to"/>
</relation></new>
</action>
</osm>
XML;
        $this->postCause($app, $id, $xml, '{"changesets":[]}');
        $cause = $this->causeJson($app, $id);
        self::assertSame('relation', $cause['items'][0]['type'] ?? '');
        self::assertTrue($cause['items'][0]['member_change'] ?? false);
    }

    public function testPriorRunWithoutCoverageProofUsesConservativeWindow(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, [], $this->lineGeom(), $this->lineGeom());
        $xml = '<?xml version="1.0"?><osm version="0.6"></osm>';
        $this->postCause($app, $id, $xml, '{"changesets":[]}');
        $cause = $this->causeJson($app, $id);
        self::assertTrue($cause['t1_conservative'] ?? false);
    }

    public function testInvalidChangesetMetadataKeepsOverpassItems(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = file_get_contents(dirname(__DIR__) . '/fixtures/overpass/adiff_modify_access.xml');
        self::assertIsString($xml);
        $this->postCause($app, $id, $xml, '{not-json');
        $cause = $this->causeJson($app, $id);
        self::assertSame(CauseResult::STATUS_OK, $cause['status'] ?? '');
        self::assertNotEmpty($cause['items']);
        self::assertTrue(
            str_contains(implode("\n", $cause['notes'] ?? []), 'Changeset-Metadaten nicht verfügbar'),
        );
    }

    public function testReplacesStaleRunningEntryAfterGeometryChange(): void
    {
        $app = $this->app();
        $geom = $this->lineGeom();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $geom, $geom);
        $repo = new FindingRepository($app->db);
        $repo->saveCause($id, CauseResult::encode([
            'scope_key' => 'old-scope',
            'status' => CauseResult::STATUS_RUNNING,
            'analyzed_at' => '2027-01-10T12:00:00Z',
        ]), '2027-01-10T12:00:00Z');
        $app->db->execute('UPDATE findings SET cur_geometry = ? WHERE id = ?', [
            Polyline::encode([new LatLon(39.61, 2.91), new LatLon(39.62, 2.91)]),
            $id,
        ]);
        $xml = '<?xml version="1.0"?><osm version="0.6"></osm>';
        $this->postCause($app, $id, $xml, '{"changesets":[]}');
        $cause = $this->causeJson($app, $id);
        self::assertSame(CauseResult::STATUS_EMPTY, $cause['status'] ?? '');
        self::assertNotSame('old-scope', $cause['scope_key'] ?? '');
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function analysisBudgetDeadlineSeconds(): array
    {
        return ['boundary second 45' => [45], 'second 46' => [46]];
    }

    /** @dataProvider analysisBudgetDeadlineSeconds */
    public function testLateOverpassWithinAnalysisBudgetSkipsOsmOnPost(int $elapsedS): void
    {
        $app = new TestApp(configExtra: [
            'net' => ['pause_s' => ['brouter' => 5, 'overpass' => 0, 'osm_api' => 0]],
        ]);
        $app->login();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $xml = file_get_contents(dirname(__DIR__) . '/fixtures/overpass/adiff_modify_access.xml');
        self::assertIsString($xml);
        $app->httpClient->push(static function (string $method, string $url) use ($app, $xml, $elapsedS): HttpResponse {
            $app->clock->advance('+' . $elapsedS . ' seconds');

            return new HttpResponse(200, [], $xml);
        });
        $response = $app->postWithCsrf('/findings/' . $id . '/cause', []);
        self::assertSame(303, $response->status);
        self::assertSame(1, $app->httpClient->count());
        $cause = $this->causeJson($app, $id);
        self::assertSame(CauseResult::STATUS_OK, $cause['status'] ?? '');
        self::assertNotEmpty($cause['items']);
    }

    public function testOverpassFailureUsesOnlyOneExternalAttempt(): void
    {
        $app = $this->app();
        $id = $this->seedFinding($app, ['coverage_complete' => true], $this->lineGeom(), $this->lineGeom());
        $this->postCause($app, $id, null);
        self::assertSame(1, $app->httpClient->count());
    }

    public function testHardCapOsmApiAtFiveRegardlessOfConfig(): void
    {
        $db = Database::memory();
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new FrozenClock()))->migrate();
        $limiter = new UsageLimiter(new ApiUsageRepository($db, new MetaRepository($db)), new FrozenClock(), ['osm_api' => 99]);
        self::assertSame(5, $limiter->limit('osm_api'));
    }

    public function testDeleteVisibleFalseCaseUnchanged(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<osm version="0.6">
<action type="delete">
  <old><way id="9" version="3" visible="false"><tag k="highway" v="path"/></way></old>
</action>
</osm>
XML;
        $change = \App\Attribution\AdiffParser::parse($xml)[0];
        self::assertFalse($change->visible);
    }
}