<?php

declare(strict_types=1);

namespace App\Job;

use App\Net\PoliteHttp;
use App\Notify\Notifier;
use App\Ops\Maintenance;
use App\Ops\WorkerLock;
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
        private readonly WorkerLock $lock,
        private readonly PoliteHttp $http,
        private readonly Scheduler $scheduler,
        private readonly SetupFlow $setup,
        private readonly CheckFlow $checks,
        private readonly RunRepository $runs,
        private readonly Maintenance $maintenance,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
        private readonly RunGuards $guards,
    ) {
    }

    /**
     * Acquires the worker lock and runs a slice. Returns null if the lock is held by someone else (cron → 204).
     *
     * @return array{steps:int,mails:int}|null
     */
    public function runLocked(int $budgetS): ?array
    {
        if (!$this->lock->tryAcquire()) {
            return null;
        }
        try {
            return $this->runSlice($this->clock->now()->modify('+' . max(1, $budgetS) . ' seconds'));
        } finally {
            $this->lock->release();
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

        if ($budget->leftS() > 10.0 && !$this->deferMaintenanceForRouting()) {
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
                $this->guards->recordLocalFailure($run, 'Technischer Fehler im Job-Schritt');
                $result = StepResult::CONTINUE;
            }
            $steps++;
            if ($result === StepResult::STOP) {
                break;
            }
            if ($result === StepResult::YIELD) {
                $excluded[$run->id] = true;
            }
            // After CONTINUE the same run may still be active; pickRun will find it again.
        }

        $mails = $this->notifier->flush(5);
        $this->http->setDeadline(null);

        return ['steps' => $steps, 'mails' => $mails];
    }

    private function deferMaintenanceForRouting(): bool
    {
        $run = $this->runs->nextInProgressExcept([]);
        if ($run !== null && $run->routingPending()) {
            return true;
        }
        $queued = $this->runs->nextQueued();

        return $queued !== null && $queued->routingPending();
    }

    /** @param array<int,true> $excluded */
    private function pickRun(array $excluded): ?\App\Repository\RunRecord
    {
        $inProgress = $this->runs->nextInProgressExcept(array_map('intval', array_keys($excluded)));
        if ($inProgress !== null) {
            // Never start a second routing run; comparing may continue when routing was yielded.
            return $inProgress;
        }
        if ($this->runs->countInStates('running') > 0) {
            return null;
        }
        $queued = $this->runs->nextQueued();
        if ($queued !== null && !isset($excluded[$queued->id])) {
            return $queued;
        }

        return null;
    }
}
