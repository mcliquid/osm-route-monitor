<?php

declare(strict_types=1);

namespace App\Job;

use App\Compare\CompareConfig;
use App\Compare\Deviation;
use App\Compare\RouteComparator;
use App\Compare\RouteLine;
use App\Db\Database;
use App\Finding\FindingService;
use App\Geo\BoundingBox;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Track;
use App\Planning\AssembledRoute;
use App\Planning\Chunk;
use App\Planning\ChunkPlanner;
use App\Planning\ReferenceBuilder;
use App\Planning\WaypointPlan;
use App\Planning\WaypointSnap;
use App\Net\BudgetExceeded;
use App\Routing\RoutingProvider;
use App\Repository\ChunkRecord;
use App\Repository\ChunkRepository;
use App\Repository\ReferenceRecord;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\Row;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Repository\WaypointSetRepository;
use App\Routing\RoutingResult;
use App\Routing\WaySegment;
use App\Support\Clock;
use App\Support\Time;

/**
 * Scheduled and manual check runs (SPECIFICATION sections 8 and 9).
 */
final class CheckFlow
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly WaypointSetRepository $waypointSets,
        private readonly RunRepository $runs,
        private readonly ChunkRepository $chunks,
        private readonly RoutingProvider $provider,
        private readonly RoutingStep $routing,
        private readonly FindingService $findings,
        private readonly RunCompletion $completion,
        private readonly CompareConfig $compare,
    ) {
    }

    public function step(RunRecord $run, Budget $budget): StepResult
    {
        return match ($run->status) {
            'waiting' => $this->beginRouting($run),
            'running' => $run->flag('compared')
                ? $this->resumeAfterCompare($run)
                : ($run->phase() === 'compare' ? $this->compare($run) : $this->routeOrAdvance($run, $budget)),
            default => StepResult::YIELD,
        };
    }

    private function captureProviderMeta(RunRecord $run, \App\Repository\RouteRecord $route): void
    {
        if ($run->profileHash !== null && $run->profileHash !== '') {
            return;
        }
        try {
            $profileHash = $this->provider->profileHash($route->profile);
            $this->runs->setProbe($run->id, $profileHash);
        } catch (BudgetExceeded) {
            // next slice
        }
    }

    private function beginRouting(RunRecord $run): StepResult
    {
        if ($this->shouldCancel($run)) {
            return StepResult::CONTINUE;
        }
        $route = $this->routes->find($run->routeId);
        $reference = $run->referenceId === null ? null : $this->references->find($run->referenceId);
        if ($route === null || $reference === null) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Referenz fehlt');

            return StepResult::CONTINUE;
        }
        if (!$this->runs->tryAdvanceStatus($run->id, 'waiting', 'running', Time::iso($this->clock->now()))) {
            return $this->runs->isActive($run->id) ? StepResult::YIELD : StepResult::CONTINUE;
        }
        $this->createChunks($run, $reference);

        return StepResult::CONTINUE;
    }

    private function createChunks(RunRecord $run, ReferenceRecord $reference): void
    {
        $this->chunks->deleteForRun($run->id);
        foreach ($reference->chunkList() as $chunk) {
            $this->chunks->insertPending($run->id, $chunk->index, $chunk->startIndex, $chunk->endIndex);
        }
        $this->runs->setChunkCounts($run->id, count($reference->chunks), 0);
    }

    private function routeOrAdvance(RunRecord $run, Budget $budget): StepResult
    {
        if ($this->shouldCancel($run)) {
            return StepResult::CONTINUE;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Route oder Stützpunkte fehlen');

            return StepResult::CONTINUE;
        }

        $plan = $this->waypointSets->findForRun($run->id)->plan;
        $result = $this->routing->step($run, $plan, $route->profile, $budget);
        if ($result !== null) {
            return $result;
        }
        $counts = $this->chunks->statusCounts($run->id);
        if ($counts['open'] > 0 || $counts['failed'] > 0) {
            $this->completion->finishTechnical($run, 'Prüfung unvollständig');

            return StepResult::CONTINUE;
        }
        $this->captureProviderMeta($run, $route);
        $summary = $run->summary;
        $summary['phase'] = 'compare';
        $this->runs->setSummary($run->id, $summary);

        return StepResult::CONTINUE;
    }

    private function compare(RunRecord $run): StepResult
    {
        if ($run->flag('compared')) {
            return $this->resumeAfterCompare($run);
        }
        if ($this->shouldCancel($run)) {
            return StepResult::CONTINUE;
        }
        $reference = $run->referenceId === null ? null : $this->references->find($run->referenceId);
        if ($reference === null) {
            $this->completion->finishTechnical($run, 'Referenz fehlt');

            return StepResult::CONTINUE;
        }

        if (!$this->runs->isActive($run->id)) {
            return StepResult::CONTINUE;
        }

        $chunkRows = $this->chunks->forRun($run->id);
        $counts = $this->chunks->statusCounts($run->id);
        if ($counts['done'] === 0 && $counts['no_route'] === 0) {
            $this->completion->finishTechnical($run, 'Alle Chunks technisch fehlgeschlagen');

            return StepResult::CONTINUE;
        }

        $plan = $this->waypointSets->findForRun($run->id)->plan;
        $assembled = $this->assembleWithSubstitutes($run, $reference, $plan, $chunkRows);
        $snaps = $assembled->snaps;
        $engineChanged = ($assembled->engineVersion !== '' && $assembled->engineVersion !== $reference->engineVersion)
            || ($run->profileHash !== null && $run->profileHash !== $reference->profileHash);
        if ($counts['open'] > 0 || $counts['failed'] > 0) {
            $this->completion->finishTechnical($run, 'Prüfung unvollständig');

            return StepResult::CONTINUE;
        }
        $partial = $counts['no_route'] > 0;
        $coverageComplete = $counts['open'] === 0 && $counts['failed'] === 0;
        $geometry = Polyline::encode($assembled->geometry);
        $storedGeometry = $coverageComplete ? $geometry : null;

        $deviations = $geometry === $reference->geometry
            ? []
            : RouteComparator::compare(
                new RouteLine($reference->points(), $reference->waySegmentList(), self::referenceSnaps($reference)),
                RouteLine::fromAssembled($assembled),
                $this->compare,
            );
        foreach ($this->routingFailures($reference, $chunkRows) as $failure) {
            $deviations[] = $failure;
        }

        $outcome = 'clean';
        foreach ($deviations as $d) {
            if ($d->kind === 'routing_failure') {
                $outcome = 'routing_failure';
                break;
            }
            $outcome = 'deviations';
        }

        $coverage = self::coverage($reference, $chunkRows);
        $attribute = [];
        $route = $this->routes->find($run->routeId);
        if ($route === null || $run->referenceId !== $route->referenceId) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Referenz gewechselt');

            return StepResult::CONTINUE;
        }

        $this->db->transaction(function () use (
            $run,
            $reference,
            $assembled,
            $storedGeometry,
            $snaps,
            $deviations,
            $outcome,
            $engineChanged,
            $partial,
            $coverageComplete,
            $coverage,
            &$attribute,
        ): void {
            if (!$this->runs->isActive($run->id)) {
                return;
            }
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'running') {
                return;
            }
            $this->runs->saveResult(
                $run->id,
                $storedGeometry,
                $assembled->geometryLengthM(),
                Row::encode(array_map(static fn (WaypointSnap $s) => $s->toArray(), $snaps)),
                $assembled->engineVersion,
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
        });

        if ($this->runs->find($run->id)?->flag('compared')) {
            return $this->resumeAfterCompare($run);
        }

        return StepResult::CONTINUE;
    }

    private function resumeAfterCompare(RunRecord $run): StepResult
    {
        if (!$run->flag('compared')) {
            return StepResult::YIELD;
        }
        if ($run->status !== 'running') {
            return StepResult::CONTINUE;
        }
        $engineChanged = $run->flag('engine_changed');
        $partial = $run->flag('partial');
        $coverageComplete = $run->flag('coverage_complete');
        $this->completion->completeCheck($run, $engineChanged, $partial, $coverageComplete);

        return StepResult::CONTINUE;
    }

    private function shouldCancel(RunRecord $run): bool
    {
        if (!$this->runs->isActive($run->id)) {
            return true;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted() || $route->status === 'paused') {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), $route === null || $route->isDeleted() ? 'Route gelöscht' : 'Route pausiert');

            return true;
        }
        if ($run->referenceId !== null && $route->referenceId !== null && $run->referenceId !== $route->referenceId) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Referenz gewechselt');

            return true;
        }

        return false;
    }

    /**
     * @param list<ChunkRecord> $chunkRows
     */
    private function assembleWithSubstitutes(RunRecord $run, ReferenceRecord $reference, WaypointPlan $plan, array $chunkRows): AssembledRoute
    {
        $results = [];
        foreach ($chunkRows as $chunk) {
            $results[] = self::chunkResult($chunk, $reference);
        }

        return ReferenceBuilder::assemble($results, $plan, $reference->chunkList(), self::snapThresholds($reference));
    }

    private static function chunkResult(ChunkRecord $chunk, ReferenceRecord $reference): RoutingResult
    {
        if ($chunk->status === 'done' && $chunk->geometry !== null) {
            return RoutingStep::resultOf($chunk);
        }

        return self::referenceSlice($reference, $chunk);
    }

    /** Reference geometry of a chunk as a stand-in when the chunk failed (partial compare, section 10.3). */
    private static function referenceSlice(ReferenceRecord $reference, ChunkRecord $chunk): RoutingResult
    {
        $from = 0.0;
        $to = $reference->lengthM;
        foreach ($reference->chunks as $row) {
            if ((int) ($row['index'] ?? -1) === $chunk->chunkIndex) {
                $from = (float) ($row['ref_from_m'] ?? 0);
                $to = (float) ($row['ref_to_m'] ?? $reference->lengthM);
                break;
            }
        }
        $track = new Track($reference->points());
        $geometry = $track->slice($from, $to);
        if (count($geometry) < 2) {
            $geometry = [$track->pointAt($from), $track->pointAt($to)];
        }
        $segments = [];
        foreach ($reference->waySegmentList() as $segment) {
            if ($segment->toM < $from || $segment->fromM > $to) {
                continue;
            }
            $segments[] = new WaySegment(max(0.0, $segment->fromM - $from), max(0.0, min($to, $segment->toM) - $from), $segment->waytags);
        }

        return new RoutingResult($geometry, \App\Geo\Haversine::length($geometry), $segments, $reference->engineVersion, 0, 0);
    }

    /**
     * @param list<ChunkRecord> $chunkRows
     * @return list<Deviation>
     */
    private function routingFailures(ReferenceRecord $reference, array $chunkRows): array
    {
        $out = [];
        foreach ($chunkRows as $chunk) {
            if ($chunk->status !== 'no_route') {
                continue;
            }
            $from = 0.0;
            $to = 0.0;
            foreach ($reference->chunks as $row) {
                if ((int) ($row['index'] ?? -1) === $chunk->chunkIndex) {
                    $from = (float) ($row['ref_from_m'] ?? 0);
                    $to = (float) ($row['ref_to_m'] ?? 0);
                    break;
                }
            }
            $track = new Track($reference->points());
            $slice = $track->slice($from, $to);
            if ($slice === []) {
                $slice = [$track->pointAt($from), $track->pointAt($to)];
            }
            $part = Polyline::encode($track->slice(max(0.0, $from - 100.0), min($track->length(), $to + 100.0)));
            $box = BoundingBox::fromPoints($slice)->buffered($this->compare->bboxBufferM);
            $raw = new Deviation('routing_failure', $from, $to, $from, $to, 0.0, $part, '', $box, [], []);
            $out[] = \App\Compare\DeviationClassifier::classify($raw, $this->compare);
        }

        return $out;
    }

    /**
     * @param list<ChunkRecord> $chunkRows
     * @return list<array{0:float,1:float,2:bool}>
     */
    private static function coverage(ReferenceRecord $reference, array $chunkRows): array
    {
        $byIndex = [];
        foreach ($chunkRows as $chunk) {
            $byIndex[$chunk->chunkIndex] = $chunk->status === 'done';
        }
        $out = [];
        foreach ($reference->chunks as $row) {
            $index = (int) ($row['index'] ?? 0);
            $out[] = [(float) ($row['ref_from_m'] ?? 0), (float) ($row['ref_to_m'] ?? 0), $byIndex[$index] ?? false];
        }

        return $out;
    }

    /** @return float|array<int,float> */
    private static function snapThresholds(ReferenceRecord $reference): float|array
    {
        $thresholds = [];
        foreach ($reference->snaps as $snap) {
            $index = (int) ($snap['index'] ?? 0);
            $thresholds[$index] = max(((float) ($snap['distance_m'] ?? 0)) + 5.0, 30.0);
        }

        return $thresholds === [] ? ReferenceBuilder::SNAP_THRESHOLD_M : $thresholds;
    }

    /** @return list<WaypointSnap> */
    private static function referenceSnaps(ReferenceRecord $reference): array
    {
        $snaps = [];
        $points = $reference->points();
        $track = new Track($points);
        foreach ($reference->snaps as $snap) {
            $index = (int) ($snap['index'] ?? 0);
            $pos = (float) ($snap['ref_pos_m'] ?? 0);
            $snaps[] = new WaypointSnap(
                $index,
                $pos,
                (float) ($snap['distance_m'] ?? 0),
                $track->pointAt($pos),
                !empty($snap['matched']) || !array_key_exists('matched', $snap),
            );
        }

        return $snaps;
    }
}
