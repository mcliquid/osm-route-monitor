<?php

declare(strict_types=1);

namespace App\Job;

use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Time;

/**
 * Run time limits and repeated local-step failure handling (SCOPE_RESET §4.3, AUDIT-001/003).
 */
final class RunGuards
{
    public function __construct(
        private readonly Clock $clock,
        private readonly RunRepository $runs,
        private readonly RunCompletion $completion,
    ) {
    }

    /** Ends runs that exceeded {@see RunLimits::MAX_RUN_HOURS}. Returns true if the run was ended. */
    public function abortIfExpired(RunRecord $run): bool
    {
        if (!in_array($run->status, ['waiting', 'running'], true)) {
            return false;
        }
        $started = $run->startedAt !== null && $run->startedAt !== ''
            ? $run->startedAt
            : $run->queuedAt;
        $deadline = Time::parse($started)->modify('+' . RunLimits::MAX_RUN_HOURS . ' hours');
        if ($this->clock->now() < $deadline) {
            return false;
        }
        $this->completion->finishTechnical($run, 'Laufzeit überschritten (72 Stunden)');

        return true;
    }

    /**
     * Counts a failed local step; after {@see RunLimits::LOCAL_STEP_ATTEMPTS} the run fails permanently.
     */
    public function recordLocalFailure(RunRecord $run, string $message): void
    {
        if (!in_array($run->status, ['waiting', 'running'], true)) {
            return;
        }
        $attempts = $this->runs->bumpLocalAttempts($run->id);
        if ($attempts >= RunLimits::LOCAL_STEP_ATTEMPTS) {
            $this->completion->finishTechnical($run, $message);
        }
    }
}