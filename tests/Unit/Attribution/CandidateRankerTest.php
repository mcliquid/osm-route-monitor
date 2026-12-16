<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\AdiffParser;
use App\Attribution\CandidateRanker;
use App\Attribution\OsmChange;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use PHPUnit\Framework\TestCase;

final class CandidateRankerTest extends TestCase
{
    /** T-ATTR-01 */
    public function testModifyAccessRanksHighNearReference(): void
    {
        $changes = AdiffParser::parse(Fixtures::read('overpass/adiff_modify_access.xml'));
        $ref = Polyline::encode(GeoFactory::line(2000.0));
        $ranked = CandidateRanker::rank($changes, $ref, $ref, 10);

        self::assertCount(1, $ranked);
        $c = $ranked[0];
        self::assertSame('no', $c->tagDiff['added']['access'] ?? null);
        self::assertGreaterThanOrEqual(0.9, $c->score);
        self::assertNotEmpty($c->reasons);
        self::assertStringContainsString('access', implode(' ', $c->reasons));
    }

    /** T-ATTR-02 */
    public function testDeleteRanksWithDeleteAction(): void
    {
        $changes = AdiffParser::parse(Fixtures::read('overpass/adiff_delete_way.xml'));
        $ref = Polyline::encode(GeoFactory::line(2000.0));
        $ranked = CandidateRanker::rank($changes, $ref, '', 10);

        self::assertNotEmpty($ranked);
        self::assertSame('delete', $ranked[0]->change->action);
        self::assertTrue($ranked[0]->geometryChanged);
    }

    /** T-ATTR-03 */
    public function testDistantElementGetsZeroProximity(): void
    {
        $far = new OsmChange(
            'way',
            9999,
            'modify',
            1,
            2,
            1,
            'x',
            '2027-01-01T00:00:00Z',
            ['highway' => 'secondary'],
            ['highway' => 'secondary', 'access' => 'no'],
            [new LatLon(40.0, 3.5), new LatLon(40.001, 3.5)],
            [new LatLon(40.0, 3.5), new LatLon(40.001, 3.5)],
        );
        $ref = Polyline::encode(GeoFactory::line(1000.0));
        $ranked = CandidateRanker::rank([$far], $ref, $ref, 10);

        self::assertSame([], $ranked, '300+ m away → proximity 0 → score 0 → dropped');
    }
}
