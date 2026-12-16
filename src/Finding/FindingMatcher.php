<?php

declare(strict_types=1);

namespace App\Finding;

use App\Compare\Fingerprint;
use App\Repository\FindingRecord;

/**
 * Assigns a deviation to an existing finding (SPECIFICATION section 7.1).
 */
final class FindingMatcher
{
    public function __construct(private readonly FindingConfig $config)
    {
    }

    /**
     * @param list<FindingRecord> $candidates
     * @param array<int,true> $taken findings that already received a deviation in this run
     */
    public function match(string $kind, float $fromM, float $toM, array $candidates, array $taken): ?FindingRecord
    {
        $best = null;
        $bestScore = null;
        foreach ($candidates as $finding) {
            if (isset($taken[$finding->id]) || Fingerprint::group($finding->kind) !== Fingerprint::group($kind)) {
                continue;
            }
            $score = $this->score($fromM, $toM, $finding->refFromM, $finding->refToM);
            if ($score !== null && ($bestScore === null || $score[0] > $bestScore[0] || ($score[0] === $bestScore[0] && $score[1] > $bestScore[1]))) {
                $best = $finding;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return array{0:float,1:float}|null [overlap, -distance] if the intervals match */
    private function score(float $a1, float $a2, float $b1, float $b2): ?array
    {
        $lengthA = $a2 - $a1;
        $lengthB = $b2 - $b1;
        $overlap = max(0.0, min($a2, $b2) - max($a1, $b1));
        $distance = max(0.0, max($a1, $b1) - min($a2, $b2));

        if ($lengthA > 0 && $lengthB > 0) {
            return $overlap / min($lengthA, $lengthB) >= $this->config->matchOverlapRatio ? [$overlap, -$distance] : null;
        }

        return $distance <= $this->config->matchPointDistanceM ? [$overlap, -$distance] : null;
    }
}
