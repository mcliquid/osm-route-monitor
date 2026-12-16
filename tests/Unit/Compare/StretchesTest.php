<?php

declare(strict_types=1);

namespace App\Tests\Unit\Compare;

use App\Compare\Fingerprint;
use App\Compare\Stretch;
use App\Compare\Stretches;
use PHPUnit\Framework\TestCase;

/**
 * T-CMP-16: behaviour exactly on the thresholds (enter 25 m, exit 12 m, min. length 50 m, merge gap 50 m).
 */
final class StretchesTest extends TestCase
{
    /**
     * @param list<float|int> $distances samples 10 m apart
     * @return list<array{0:float,1:float}>
     */
    private static function find(array $distances): array
    {
        $positions = array_map(static fn (int $i): float => $i * 10.0, array_keys($distances));
        $stretches = Stretches::find($positions, array_map('floatval', $distances), 25.0, 12.0, 50.0, 50.0);

        return array_map(static fn (Stretch $s): array => [$s->fromM, $s->toM], $stretches);
    }

    public function testDistanceEqualToEnterThresholdDoesNotStartAStretch(): void
    {
        self::assertSame([], self::find([0, 25, 25, 25, 25, 25, 25, 25, 25, 0]));
        self::assertSame([[10.0, 80.0]], self::find([0, 25.01, 25, 25, 25, 25, 25, 25, 25, 0]));
    }

    public function testDistanceEqualToExitThresholdEndsTheStretch(): void
    {
        self::assertSame([[20.0, 70.0]], self::find([0, 12, 30, 30, 30, 30, 30, 30, 12, 0]));
        self::assertSame([[10.0, 80.0]], self::find([0, 12.01, 30, 30, 30, 30, 30, 30, 12.01, 0]));
    }

    public function testStretchOfExactlyMinimumLengthIsKeptAndShorterOneDropped(): void
    {
        self::assertSame([[20.0, 70.0]], self::find([0, 0, 30, 30, 30, 30, 30, 30, 0, 0]));
        self::assertSame([], self::find([0, 0, 30, 30, 30, 30, 30, 0, 0, 0]));
    }

    public function testShortStretchIsKeptOnlyIfFartherThanThreeTimesEnter(): void
    {
        self::assertSame([], self::find([0, 0, 75, 0, 0]));
        self::assertSame([[20.0, 20.0]], self::find([0, 0, 75.01, 0, 0]));
    }

    public function testGapEqualToMergeGapStaysSeparate(): void
    {
        $gap50 = [0, 30, 30, 30, 30, 30, 30, 0, 0, 0, 0, 30, 30, 30, 30, 30, 30, 0];
        self::assertSame([[10.0, 60.0], [110.0, 160.0]], self::find($gap50));

        $gap40 = [0, 30, 30, 30, 30, 30, 30, 0, 0, 0, 30, 30, 30, 30, 30, 30, 0];
        self::assertSame([[10.0, 150.0]], self::find($gap40));
    }

    public function testFingerprintGroupsDetourAndGeometryShift(): void
    {
        self::assertSame(Fingerprint::of('detour', 1020, 1290), Fingerprint::of('geometry_shift', 1000, 1300));
        self::assertNotSame(Fingerprint::of('detour', 1000, 1300), Fingerprint::of('waypoint_shift', 1000, 1300));
        self::assertNotSame(Fingerprint::of('detour', 1000, 1300), Fingerprint::of('detour', 1200, 1300));
    }
}
