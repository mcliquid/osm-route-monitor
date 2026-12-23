<?php

declare(strict_types=1);

namespace App\Job;

use App\Repository\ReferenceRecord;
use App\Repository\RunRecord;
use App\Routing\DataVersion;
use App\Support\Time;
use DateTimeImmutable;

/**
 * Skip rule of SPECIFICATION section 8.3: a check is skipped only if nothing that influences the routing can have
 * changed since the comparison base. Every unknown (null) value means "route again".
 */
final class SkipDecider
{
    /**
     * @param RunRecord|null $lastCompleted last completed, not partial check of this reference (the comparison base);
     *        null = the reference itself
     */
    public static function shouldSkip(
        RunRecord $run,
        ReferenceRecord $reference,
        ?RunRecord $lastCompleted,
        ?DataVersion $dataVersion,
        ?string $profileHash,
        DateTimeImmutable $now,
        int $forceFullCheckDays,
    ): bool {
        if ($dataVersion === null || ($run->isManual() && $run->flag('force'))) {
            return false;
        }

        $baseFingerprint = $lastCompleted !== null ? $lastCompleted->dataFingerprint : $reference->dataFingerprint;
        if ($baseFingerprint === null || $baseFingerprint !== $dataVersion->fingerprint) {
            return false;
        }

        $baseProfileHash = $lastCompleted !== null ? $lastCompleted->profileHash : $reference->profileHash;
        if ($baseProfileHash !== $profileHash) {
            return false;
        }

        $baseEngine = $lastCompleted !== null ? $lastCompleted->engineVersion : $reference->engineVersion;
        if (self::isUnknownEngine($baseEngine) || self::isUnknownEngine($reference->engineVersion)) {
            return false;
        }
        if ($run->engineVersion !== null && $run->engineVersion !== '' && $run->engineVersion !== $baseEngine) {
            return false;
        }

        $lastFull = $lastCompleted?->finishedAt ?? $reference->createdAt;

        return Time::parse($lastFull) > $now->modify('-' . $forceFullCheckDays . ' days');
    }

    private static function isUnknownEngine(?string $engine): bool
    {
        if ($engine === null || $engine === '') {
            return true;
        }
        $lower = strtolower($engine);

        return $lower === 'unknown' || str_contains($lower, 'unknown');
    }
}
