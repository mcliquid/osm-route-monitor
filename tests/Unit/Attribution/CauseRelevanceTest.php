<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribution;

use App\Attribution\CauseRelevance;
use App\Attribution\CauseTagDiff;
use App\Attribution\OsmChange;
use PHPUnit\Framework\TestCase;

final class CauseRelevanceTest extends TestCase
{
    public function testAccessChangeIsLikely(): void
    {
        $change = new OsmChange(
            'way',
            1,
            'modify',
            1,
            2,
            10,
            null,
            null,
            ['highway' => 'secondary'],
            ['highway' => 'secondary', 'access' => 'no'],
            [],
            [],
        );
        $diff = CauseTagDiff::diff($change->oldTags, $change->newTags);
        self::assertSame(CauseRelevance::LIKELY, CauseRelevance::tier($change, $diff, false));
    }

    public function testNameOnlyChangeIsUnlikely(): void
    {
        $change = new OsmChange(
            'way',
            2,
            'modify',
            1,
            2,
            11,
            null,
            null,
            ['highway' => 'residential', 'name' => 'Alt'],
            ['highway' => 'residential', 'name' => 'Neu'],
            [],
            [],
        );
        $diff = CauseTagDiff::diff($change->oldTags, $change->newTags);
        self::assertSame(CauseRelevance::UNLIKELY, CauseRelevance::tier($change, $diff, false));
    }
}