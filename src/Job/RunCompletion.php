<?php

declare(strict_types=1);

namespace App\Job;

use App\Db\Database;
use App\Notify\Notifier;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;

/**
 * Atomically finishes a check run including schedule and outbox (AUDIT-002).
 */
final class RunCompletion
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly RunRepository $runs,
        private readonly Scheduler $scheduler,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
    ) {
    }

    public function completeCheck(RunRecord $run, bool $engineChanged, bool $partial, bool $coverageComplete): void
    {
        if ($run->isSetup()) {
            return;
        }
        $nowIso = Time::iso($this->clock->now());
        $this->db->transaction(function () use ($run, $engineChanged, $partial, $coverageComplete, $nowIso): void {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || !in_array($fresh->status, ['comparing', 'attributing'], true)) {
                return;
            }
            $summary = $fresh->summary;
            $summary['compared'] = true;
            $summary['partial'] = $partial;
            $summary['engine_changed'] = $engineChanged;
            $summary['coverage_complete'] = $coverageComplete;
            $this->runs->setSummary($run->id, $summary);
            $this->runs->finish($run->id, 'completed', $nowIso);
            $finished = $this->runs->find($run->id);
            if ($finished === null) {
                return;
            }
            $this->scheduler->afterRun($finished);
            $this->notifier->queueForRun($run->id);
        });
        $this->logger->info('check completed', ['run' => $run->id]);
    }

    public function completeSkipped(RunRecord $run): void
    {
        if ($run->isSetup()) {
            return;
        }
        $nowIso = Time::iso($this->clock->now());
        $this->db->transaction(function () use ($run, $nowIso): void {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'probing') {
                return;
            }
            $this->runs->finish($run->id, 'skipped_unchanged', $nowIso);
            $finished = $this->runs->find($run->id);
            if ($finished === null) {
                return;
            }
            $this->scheduler->afterRun($finished);
        });
        $this->logger->info('check skipped', ['run' => $run->id]);
    }

    public function finishTechnical(RunRecord $run, string $message): void
    {
        if ($run->isSetup()) {
            return;
        }
        $nowIso = Time::iso($this->clock->now());
        $this->db->transaction(function () use ($run, $message, $nowIso): void {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || !in_array($fresh->status, ['queued', 'probing', 'routing', 'comparing', 'attributing'], true)) {
                return;
            }
            $this->runs->finish($run->id, 'failed_technical', $nowIso, 'TECHNICAL', $message);
            $finished = $this->runs->find($run->id);
            if ($finished !== null) {
                $this->scheduler->afterRun($finished);
            }
        });
        $this->logger->warning('check failed technically', ['run' => $run->id, 'message' => $message]);
    }
}