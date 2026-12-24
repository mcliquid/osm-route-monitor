<?php

declare(strict_types=1);

namespace App\Job;

use App\Compare\Deviation;
use App\Db\Database;
use App\Finding\FindingService;
use App\Notify\Notifier;
use App\Repository\ReferenceRecord;
use App\Repository\RouteRepository;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;

/**
 * Atomically finishes a check run including schedule and mail markers (AUDIT-002/003).
 */
final class RunCompletion
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly RunRepository $runs,
        private readonly RouteRepository $routes,
        private readonly Scheduler $scheduler,
        private readonly FindingService $findings,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param list<Deviation> $deviations
     * @param list<array{0:float,1:float,2:bool}> $coverage
     */
    public function publishCheckSuccess(
        RunRecord $run,
        ReferenceRecord $reference,
        ?string $storedGeometry,
        float $lengthM,
        string $snapsJson,
        string $engineVersion,
        ?string $outcome,
        array $deviations,
        array $coverage,
        bool $engineChanged,
        bool $partial,
        bool $coverageComplete,
    ): void {
        if ($run->isSetup()) {
            return;
        }
        $nowIso = Time::iso($this->clock->now());
        $this->db->transaction(function () use (
            $run,
            $reference,
            $storedGeometry,
            $lengthM,
            $snapsJson,
            $engineVersion,
            $outcome,
            $deviations,
            $coverage,
            $engineChanged,
            $partial,
            $coverageComplete,
            $nowIso,
        ): void {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'running') {
                return;
            }

            $this->runs->saveResult(
                $run->id,
                $storedGeometry,
                $lengthM,
                $snapsJson,
                $engineVersion,
                $outcome,
            );
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'running') {
                return;
            }

            $attribute = $this->findings->ingestRun($fresh, $reference->id, $deviations, $coverage, $engineChanged, $partial);
            $summary = $fresh->summary;
            $summary['compared'] = true;
            $summary['partial'] = $partial;
            $summary['engine_changed'] = $engineChanged;
            $summary['coverage_complete'] = $coverageComplete;
            $summary['deviation_count'] = count($deviations);
            $summary['attribute'] = $attribute;
            $this->runs->setSummary($run->id, $summary);
            $this->runs->finish($run->id, 'completed', $nowIso);
            $finished = $this->runs->find($run->id);
            if ($finished === null) {
                return;
            }
            $this->scheduler->afterRun($finished);
            $this->notifier->queueForRun($run->id);
        });
        $this->logger->info('check published', ['run' => $run->id]);
    }

    public function finishTechnical(RunRecord $run, string $message): void
    {
        $nowIso = Time::iso($this->clock->now());
        if ($run->isSetup()) {
            $this->db->transaction(function () use ($run, $message, $nowIso): void {
                $fresh = $this->runs->find($run->id);
                if ($fresh === null || !in_array($fresh->status, ['waiting', 'running'], true)) {
                    return;
                }
                $this->runs->finish($run->id, 'failed', $nowIso, 'TECHNICAL', $message);
                $route = $this->routes->find($run->routeId);
                if ($route !== null && !in_array($route->status, ['active', 'paused'], true)) {
                    $this->routes->setStatus($run->routeId, 'setup_failed', $nowIso);
                }
            });
            $this->logger->warning('setup failed technically', ['run' => $run->id, 'message' => $message]);

            return;
        }
        $this->db->transaction(function () use ($run, $message, $nowIso): void {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || !in_array($fresh->status, ['waiting', 'running'], true)) {
                return;
            }
            $this->runs->finish($run->id, 'failed', $nowIso, 'TECHNICAL', $message);
            $finished = $this->runs->find($run->id);
            if ($finished !== null) {
                $this->scheduler->afterRun($finished);
            }
        });
        $this->logger->warning('check failed technically', ['run' => $run->id, 'message' => $message]);
    }
}