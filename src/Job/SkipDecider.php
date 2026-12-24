<?php

declare(strict_types=1);

namespace App\Job;

use App\Repository\ReferenceRecord;
use App\Repository\RunRecord;
use App\Routing\DataVersion;
use DateTimeImmutable;

/**
 * Skip logic removed in scope reset (Block A): checks always route fresh.
 */
final class SkipDecider
{
    public static function shouldSkip(
        RunRecord $run,
        ReferenceRecord $reference,
        ?RunRecord $lastCompleted,
        ?DataVersion $dataVersion,
        ?string $profileHash,
        DateTimeImmutable $now,
        int $forceFullCheckDays,
    ): bool {
        return false;
    }
}