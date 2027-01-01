<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\AdiffParser;
use App\Attribution\CauseAnalyzer;
use App\Attribution\CauseResult;
use App\Attribution\OsmApiReader;
use App\Attribution\OsmChange;
use App\Db\Database;
use App\Db\Migrator;
use App\Net\UsageLimiter;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Repository\ApiUsageRepository;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\MetaRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\FrozenClock;
use App\Support\ValidationException;
use App\Tests\Integration\DbFixtures;
use App\Tests\Support\NetHarness;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CauseCodexRegressionTest extends TestCase
{
    public function testValidEmptyOverpassEnvelopeParsesToNoChanges(): void
    {
        $xml = '<?xml version="1.0"?><osm version="0.6"></osm>';
        AdiffParser::assertValidEnvelope($xml);
        self::assertSame([], AdiffParser::parse($xml));
    }

    public function testRemarkIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        AdiffParser::assertValidEnvelope('<?xml version="1.0"?><osm><remark>timeout</remark></osm>');
    }

    public function testIncompleteModifyIsRejected(): void
    {
        $xml = '<?xml version="1.0"?><osm version="0.6"><action type="modify"><old><way id="1" version="1"/></old></action></osm>';
        AdiffParser::assertValidEnvelope($xml);
        $this->expectException(ValidationException::class);
        iterator_to_array(AdiffParser::each($xml));
    }

    public function testVersionJumpAttributesChangesetOfIntroducingVersion(): void
    {
        $history = [
            ['version' => 3, 'changeset' => 90, 'tags' => ['highway' => 'residential']],
            ['version' => 4, 'changeset' => 91, 'tags' => ['highway' => 'residential', 'access' => 'no']],
            ['version' => 5, 'changeset' => 92, 'tags' => ['highway' => 'residential', 'access' => 'no']],
        ];
        $diff = ['added' => ['access' => 'no'], 'removed' => [], 'changed' => []];
        $method = new ReflectionMethod(\App\Attribution\CauseAnalyzer::class, 'tagChangesFromHistory');
        $method->setAccessible(true);
        $result = $method->invoke(null, $history, 3, 5, $diff);
        self::assertSame(91, $result['changeset']);
        self::assertFalse($result['unclear']);
    }

    public function testDeleteVisibleFalseIsHardDelete(): void
    {
        $change = new OsmChange('way', 1, 'delete', 1, null, 1, null, null, ['highway' => 'path'], [], [new \App\Geo\LatLon(1, 1)], [], [], visible: false);
        self::assertSame('deleted', $this->geometryLabel($change, true));
    }

    public function testDeleteVisibleTrueIsFilterExit(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<osm version="0.6">
<action type="delete">
  <old><way id="9" version="3"><tag k="highway" v="path"/></way></old>
  <new><way id="9" visible="true"/></new>
</action>
</osm>
XML;
        $change = AdiffParser::parse($xml)[0];
        self::assertTrue($change->visible);
        self::assertSame('filtered', $this->displayAction($change));
    }

    public function testScopeKeyChangesWhenGeometryChanges(): void
    {
        $a = $this->finding('aaa', 'bbb');
        $b = $this->finding('aaa', 'ccc');
        $k1 = CauseResult::scopeKey($a, '2027-01-01T00:00:00Z', '2027-01-02T00:00:00Z');
        $k2 = CauseResult::scopeKey($b, '2027-01-01T00:00:00Z', '2027-01-02T00:00:00Z');
        self::assertNotSame($k1, $k2);
    }

    public function testHardCapLimitsOverpassAtFive(): void
    {
        $db = Database::memory();
        (new Migrator($db, dirname(__DIR__, 3) . '/migrations', new FrozenClock()))->migrate();
        $limiter = new UsageLimiter(new ApiUsageRepository($db, new MetaRepository($db)), new FrozenClock(), ['overpass' => 999]);
        self::assertSame(5, $limiter->limit('overpass'));
    }

    public function testPartialCompletedRunIsNotSuitablePrior(): void
    {
        $run = $this->runRecord(['partial' => true]);
        $method = new ReflectionMethod(CauseAnalyzer::class, 'isSuitablePriorRun');
        $method->setAccessible(true);
        self::assertFalse($method->invoke(null, $run));
    }

    public function testHistoryGapYieldsUnclearChangeset(): void
    {
        $history = [
            ['version' => 3, 'changeset' => 90, 'tags' => ['highway' => 'residential']],
            ['version' => 5, 'changeset' => 92, 'tags' => ['highway' => 'residential', 'access' => 'no']],
        ];
        $diff = ['added' => ['access' => 'no'], 'removed' => [], 'changed' => []];
        $method = new ReflectionMethod(CauseAnalyzer::class, 'tagChangesFromHistory');
        $method->setAccessible(true);
        $result = $method->invoke(null, $history, 3, 5, $diff);
        self::assertTrue($result['unclear']);
        self::assertNull($result['changeset']);
    }

    public function testWaySameVersionTwoMovedNodesYieldsUnclearChangeset(): void
    {
        $way = new OsmChange(
            'way',
            10,
            'modify',
            2,
            2,
            99,
            null,
            null,
            ['highway' => 'path'],
            ['highway' => 'path'],
            [new LatLon(1, 1), new LatLon(2, 2)],
            [new LatLon(1.1, 1.1), new LatLon(2.1, 2.1)],
            newNdIds: [101, 102],
        );
        $nodeMods = [
            101 => new OsmChange('node', 101, 'modify', 1, 2, 50, null, null, [], [], [new LatLon(1, 1)], [new LatLon(1.1, 1.1)]),
            102 => new OsmChange('node', 102, 'modify', 1, 2, 51, null, null, [], [], [new LatLon(2, 2)], [new LatLon(2.1, 2.1)]),
        ];
        $method = new ReflectionMethod(CauseAnalyzer::class, 'attributedChangeset');
        $method->setAccessible(true);
        [$cs, $unclear] = $method->invoke(null, $way, $nodeMods, true);
        self::assertNull($cs);
        self::assertTrue($unclear);
    }

    public function testCanResumeRunningWhenScopeMatches(): void
    {
        $decoded = ['scope_key' => 'abc', 'status' => CauseResult::STATUS_RUNNING];
        self::assertTrue(CauseResult::canResumeRunning($decoded, 'abc'));
        self::assertFalse(CauseResult::canResumeRunning($decoded, 'other'));
    }

    public function testClaimCauseAllowsResumeOnSameRunningScope(): void
    {
        $db = Database::memory();
        (new Migrator($db, dirname(__DIR__, 3) . '/migrations', new FrozenClock()))->migrate();
        $routeId = DbFixtures::insertRoute($db);
        $refId = DbFixtures::insertReference($db, $routeId, '[]', 'confirmed', '2027-01-01T00:00:00Z');
        $runId = DbFixtures::insertRun($db, $routeId, '[]', 'check', 'manual', 'completed');
        $db->execute(
            'INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m,
                ref_geometry, cur_geometry, fingerprint, first_run_id, last_seen_run_id, created_at, updated_at)
             VALUES (?, ?, \'detour\', \'open\', \'minor\', \'t\', 0, 1, \'r\', \'c\', \'fp\', ?, ?, ?, ?)',
            [$routeId, $refId, $runId, $runId, '2027-01-15T12:00:00Z', '2027-01-15T12:00:00Z'],
        );
        $findingId = $db->lastInsertId();
        $scope = 'scope-1';
        $repo = new FindingRepository($db);
        $repo->saveCause($findingId, CauseResult::encode([
            'scope_key' => $scope,
            'status' => CauseResult::STATUS_RUNNING,
            'analyzed_at' => '2027-01-15T12:00:00Z',
        ]), '2027-01-15T12:00:00Z');
        self::assertTrue($repo->claimCauseInvestigation($findingId, $scope, '2027-01-15T12:01:00Z'));
    }

    public function testTimeWindowFallsBackWhenOnlyPartialPriorExists(): void
    {
        [$analyzer, $finding] = $this->causeScenario(partialPrior: true);
        $window = $analyzer->timeWindow($finding);
        self::assertTrue($window['conservative']);
    }

    public function testOverpassFindingsKeptWhenOsmChangesetsBlocked(): void
    {
        [$analyzer, $finding] = $this->causeScenario(partialPrior: false);
        $xml = file_get_contents(dirname(__DIR__, 2) . '/fixtures/overpass/adiff_modify_access.xml');
        self::assertIsString($xml);
        $net = new NetHarness();
        $net->client->pushStatus(403, 'forbidden');
        $osm = new OsmApiReader($net->http, 'https://api.openstreetmap.org', 'https://example.test/');
        $result = $analyzer->investigate($finding, null, null, static fn (): string => $xml, $osm, null, null);
        self::assertSame(CauseResult::STATUS_OK, $result['status']);
        self::assertNotSame([], $result['items']);
        self::assertTrue(
            str_contains(implode("\n", $result['notes']), 'Changeset-Metadaten nicht verfügbar'),
        );
    }

    public function testRestrictionWithoutGeometryKeptWithUnknownLine(): void
    {
        [$analyzer, $finding] = $this->causeScenario(partialPrior: false);
        $xml = file_get_contents(dirname(__DIR__, 2) . '/fixtures/overpass/adiff_restriction.xml');
        self::assertIsString($xml);
        $net = new NetHarness();
        $net->client->pushStatus(200, '{"changesets":[]}');
        $osm = new OsmApiReader($net->http, 'https://api.openstreetmap.org', 'https://example.test/');
        $result = $analyzer->investigate($finding, null, null, static fn (): string => $xml, $osm, null, null);
        self::assertSame(CauseResult::STATUS_OK, $result['status']);
        $rel = null;
        foreach ($result['items'] as $item) {
            if ($item['type'] === 'relation') {
                $rel = $item;
                break;
            }
        }
        self::assertNotNull($rel);
        self::assertSame('unknown', $rel['line']);
    }

    public function testVersionJumpWithExhaustedHistoryBudgetMarksUnclear(): void
    {
        [$analyzer, $finding] = $this->causeScenario(partialPrior: false, maxHistoryFetches: 0);
        $xml = <<<'XML'
<?xml version="1.0"?><osm version="0.6">
<action type="modify">
<old><way id="1001" version="3"><nd lat="39.600000" lon="2.900000"/><tag k="highway" v="secondary"/></way></old>
<new><way id="1001" version="5" changeset="999"><nd lat="39.600000" lon="2.900000"/><tag k="highway" v="secondary"/><tag k="access" v="no"/></way></new>
</action>
</osm>
XML;
        $osm = new OsmApiReader((new NetHarness())->http, 'https://api.openstreetmap.org', 'https://example.test/');
        $result = $analyzer->investigate($finding, null, null, static fn (): string => $xml, $osm, null, null);
        self::assertNotEmpty($result['items']);
        self::assertTrue($result['items'][0]['changeset_unclear']);
        self::assertNull($result['items'][0]['changeset_id']);
    }

    /** @return array{0:CauseAnalyzer,1:FindingRecord} */
    private function causeScenario(bool $partialPrior, int $maxHistoryFetches = 3): array
    {
        $db = Database::memory();
        (new Migrator($db, dirname(__DIR__, 3) . '/migrations', new FrozenClock()))->migrate();
        $routeId = DbFixtures::insertRoute($db);
        $refId = DbFixtures::insertReference($db, $routeId, '[]', 'confirmed', '2027-01-01T00:00:00Z');
        $geom = Polyline::encode([new LatLon(39.6, 2.9), new LatLon(39.6018, 2.9)]);
        $okSummary = json_encode(['partial' => false, 'coverage_complete' => true], JSON_THROW_ON_ERROR);
        $partialSummary = json_encode(['partial' => true, 'coverage_complete' => true], JSON_THROW_ON_ERROR);
        $db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
             VALUES (?, ?, 'setup', '[]', 'setup', 'completed', '2027-01-05T00:00:00Z', '2027-01-05T00:00:00Z', '2027-01-05T01:00:00Z', ?)",
            [$routeId, $refId, $okSummary],
        );
        $refRunId = $db->lastInsertId();
        $db->execute('UPDATE reference_routes SET created_run_id = ? WHERE id = ?', [$refRunId, $refId]);
        if ($partialPrior) {
            $db->execute(
                "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
                 VALUES (?, ?, 'check', '[]', 'manual', 'completed', '2027-01-08T00:00:00Z', '2027-01-08T00:00:00Z', '2027-01-08T01:00:00Z', ?)",
                [$routeId, $refId, $partialSummary],
            );
        } else {
            $db->execute(
                "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
                 VALUES (?, ?, 'check', '[]', 'manual', 'completed', '2027-01-08T00:00:00Z', '2027-01-08T00:00:00Z', '2027-01-08T01:00:00Z', ?)",
                [$routeId, $refId, $okSummary],
            );
        }
        $db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, started_at, finished_at, summary)
             VALUES (?, ?, 'check', '[]', 'manual', 'completed', '2027-01-10T12:00:00Z', '2027-01-10T12:00:00Z', '2027-01-10T13:00:00Z', ?)",
            [$routeId, $refId, $okSummary],
        );
        $discoverId = $db->lastInsertId();
        $db->execute(
            'INSERT INTO findings (route_id, reference_id, kind, state, severity, title, ref_from_m, ref_to_m,
                ref_geometry, cur_geometry, fingerprint, first_run_id, last_seen_run_id, created_at, updated_at)
             VALUES (?, ?, \'detour\', \'open\', \'minor\', \'t\', 0, 1, ?, ?, \'fp\', ?, ?, ?, ?)',
            [$routeId, $refId, $geom, $geom, $discoverId, $discoverId, '2027-01-10T13:00:00Z', '2027-01-10T13:00:00Z'],
        );
        $finding = (new FindingRepository($db))->find($db->lastInsertId());
        self::assertNotNull($finding);
        $analyzer = new CauseAnalyzer(new RunRepository($db), new ReferenceRepository($db), $maxHistoryFetches);

        return [$analyzer, $finding];
    }

    /** @param array<string,mixed> $summary */
    private function runRecord(array $summary): RunRecord
    {
        return new RunRecord(
            1,
            1,
            1,
            'check',
            'manual',
            '[]',
            0,
            'completed',
            'clean',
            0,
            null,
            null,
            0,
            0,
            null,
            '2027-01-01T00:00:00Z',
            '2027-01-01T00:00:00Z',
            '2027-01-01T01:00:00Z',
            $summary,
        );
    }

    private function finding(string $ref, string $cur): FindingRecord
    {
        return new FindingRecord(1, 1, 1, 'detour', 'open', 'minor', 't', 0, 1, $ref, $cur, 0, 0, 1, 1, null, 'fp', null, 0, '', null, 'x', 'x');
    }

    private function geometryLabel(OsmChange $change, bool $changed): string
    {
        $method = new ReflectionMethod(\App\Attribution\CauseAnalyzer::class, 'geometryLabel');
        $method->setAccessible(true);

        return $method->invoke(null, $change, $changed);
    }

    private function displayAction(OsmChange $change): string
    {
        $method = new ReflectionMethod(\App\Attribution\CauseAnalyzer::class, 'displayAction');
        $method->setAccessible(true);

        return $method->invoke(null, $change);
    }
}