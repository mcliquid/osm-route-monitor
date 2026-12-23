<?php

declare(strict_types=1);

namespace App\Job;

use App\Net\PoliteHttp;
use App\Notify\Notifier;
use App\Ops\Maintenance;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use DateTimeImmutable;
use Throwable;

/**
 * One work slice of the job runner (SPECIFICATION section 9).
 */
final class JobRunner
{
    public function __construct(
        private readonly Clock $clock,
        private readonly Lease $lease,
        private readonly PoliteHttp $http,
        private readonly Scheduler $scheduler,
        private readonly SetupFlow $setup,
        private readonly CheckFlow $checks,
        private readonly RunRepository $runs,
        private readonly Maintenance $maintenance,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Acquires the worker lease and runs a slice. Returns null if the lease is held by someone else (cron → 204).
     *
     * @return array{steps:int,mails:int}|null
     */
    public function runLocked(int $budgetS): ?array
    {
        if (!$this->lease->acquire()) {
            return null;
        }
        try {
            return $this->runSlice($this->clock->now()->modify('+' . max(1, $budgetS) . ' seconds'));
        } finally {
            $this->lease->release();
            $this->http->setDeadline(null);
        }
    }

    /**
     * @return array{steps:int,mails:int}
     */
    public function runSlice(DateTimeImmutable $deadline): array
    {
        $budget = new Budget($this->clock, $deadline);
        $this->http->setDeadline($deadline);
        $steps = 0;
        $excluded = [];

        if ($budget->leftS() > 10.0) {
            $this->maintenance->run($budget);
        }
        $this->scheduler->enqueueDue();

        while ($budget->leftS() > 0.0) {
            $run = $this->pickRun($excluded);
            if ($run === null) {
                break;
            }
            try {
                $result = $run->isSetup() ? $this->setup->step($run, $budget) : $this->checks->step($run, $budget);
            } catch (Throwable $e) {
                $this->logger->exception('job step failed', $e, ['run' => $run->id, 'status' => $run->status]);
                throw $e;
            }
            $steps++;
            if (!$this->lease->renew()) {
                $this->logger->warning('worker lease lost', ['run' => $run->id]);
                break;
            }
            if ($result === StepResult::STOP) {
                break;
            }
            if ($result === StepResult::YIELD) {
                $excluded[$run->id] = true;
            }
            // After CONTINUE the same run may still be active; pickRun will find it again.
        }

        $mails = 0;
        if ($this->lease->renew()) {
            $mails = $this->notifier->flush(5);
        } else {
            $this->logger->warning('worker lease lost before mail flush');
        }
        $this->http->setDeadline(null);

        return ['steps' => $steps, 'mails' => $mails];
    }

    /** @param array<int,true> $excluded */
    private function pickRun(array $excluded): ?\App\Repository\RunRecord
    {
        $inProgress = $this->runs->nextInProgressExcept(array_map('intval', array_keys($excluded)));
        if ($inProgress !== null) {
            // Never start a second probing/routing run; comparing/attributing may continue when the active
            // routing run was yielded (waiting for a retry).
            if (in_array($inProgress->status, ['probing', 'routing'], true)
                || $this->runs->countInStates('probing', 'routing') === 0
                || in_array($inProgress->status, ['comparing', 'attributing'], true)) {
                return $inProgress;
            }
        }
        if ($this->runs->countInStates('probing', 'routing') > 0) {
            return null;
        }
        $queued = $this->runs->nextQueued();
        if ($queued !== null && !isset($excluded[$queued->id])) {
            return $queued;
        }

        return null;
    }
}
