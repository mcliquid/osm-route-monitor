<?php

declare(strict_types=1);

namespace App\Job;

use App\Db\Database;
use App\Finding\FindingService;
use App\Geo\BoundingBox;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\SegmentIndex;
use App\Geo\Track;
use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Planning\AssembledRoute;
use App\Planning\Chunk;
use App\Planning\ChunkConfig;
use App\Planning\ChunkPlanner;
use App\Planning\PlannerConfig;
use App\Planning\ReferenceBuilder;
use App\Planning\Waypoint;
use App\Planning\WaypointPlan;
use App\Planning\WaypointPlanner;
use App\Planning\WaypointSnap;
use App\Repository\ChunkRecord;
use App\Repository\ChunkRepository;
use App\Repository\NewReference;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRecord;
use App\Repository\RouteRepository;
use App\Repository\Row;
use App\Repository\RunAlreadyActive;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Repository\WaypointSetRepository;
use App\Routing\RoutingProvider;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use App\Support\ValidationException;

/**
 * Setup of a route (SPECIFICATION section 5.3): plan waypoints, route, refine, build a candidate, confirm.
 */
final class SetupFlow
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
        private readonly Scheduler $scheduler,
        private readonly Logger $logger,
        private readonly PlannerConfig $planner,
        private readonly ChunkConfig $chunkConfig,
    ) {
    }

    /**
     * Starts a setup run. Modes: auto (plan from GPX), manual (given plan), rebase (current reference's set).
     *
     * @throws ValidationException
     * @throws RunAlreadyActive
     */
    public function start(int $routeId, string $mode, ?WaypointPlan $plan = null): int
    {
        return $this->db->transaction(function () use ($routeId, $mode, $plan): int {
            $route = $this->requireEditable($routeId);
            $nowIso = Time::iso($this->clock->now());
            $this->references->discardCandidates($routeId);

            $reuseRunId = null;
            if ($mode === 'auto') {
                $track = WaypointPlanner::prepare(Polyline::decode($route->gpxGeometry), $this->planner);
                $setId = $this->waypointSets->insert($routeId, 'auto', WaypointPlanner::plan($track, $this->planner), $nowIso);
            } elseif ($mode === 'manual') {
                if ($plan === null || $plan->count() < 2) {
                    throw new ValidationException('Mindestens Start- und Endpunkt sind nötig.');
                }
                $setId = $this->waypointSets->insert($routeId, 'manual', $plan, $nowIso);
                // Reuse finished chunks of the previous setup whose waypoint coordinates still match.
                $reuseRunId = $this->runs->latestSetup($routeId)?->id;
            } elseif ($mode === 'rebase') {
                $reference = $this->references->current($routeId);
                if ($reference === null) {
                    throw new ValidationException('Es gibt keine bestätigte Referenz zum Neubauen.');
                }
                $set = $this->waypointSets->find($reference->waypointSetId);
                if ($set === null) {
                    throw new ValidationException('Der Stützpunktsatz der Referenz fehlt.');
                }
                $setId = $set->id;
            } else {
                throw new ValidationException('Unbekannter Setup-Modus.');
            }

            $summary = ['mode' => $mode, 'pass' => 0];
            if ($reuseRunId !== null) {
                $summary['reuse_run_id'] = $reuseRunId;
            }
            $runId = $this->runs->insert($routeId, null, $setId, 'setup', $nowIso, $summary);
            if (!in_array($route->status, ['active', 'paused'], true)) {
                $this->routes->setStatus($routeId, 'setup_running', $nowIso);
            }
            $this->logger->info('setup started', ['route' => $routeId, 'run' => $runId, 'mode' => $mode]);

            return $runId;
        });
    }

    /** One unit of a setup run (queued → probing → routing → finalize / refine). */
    public function step(RunRecord $run, Budget $budget): StepResult
    {
        return match ($run->status) {
            'queued' => $this->enterProbing($run),
            'probing' => $this->probe($run, $budget),
            'routing' => $this->routeOrAdvance($run, $budget),
            default => StepResult::YIELD,
        };
    }

    private function enterProbing(RunRecord $run): StepResult
    {
        $this->runs->markStarted($run->id, 'probing', Time::iso($this->clock->now()));

        return StepResult::CONTINUE;
    }

    private function probe(RunRecord $run, Budget $budget): StepResult
    {
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted()) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Route gelöscht');

            return StepResult::CONTINUE;
        }
        if (!$budget->allowsRequest()) {
            return StepResult::STOP;
        }

        $box = BoundingBox::fromJson($route->bbox);
        $dataVersion = null;
        $profileHash = null;
        try {
            $dataVersion = $this->provider->dataVersion($box);
            $profileHash = $this->provider->profileHash($route->profile);
        } catch (BudgetExceeded) {
            return StepResult::STOP;
        } catch (LimitReached | CircuitOpen) {
            // Probes that fail are treated as "unknown"; the setup still routes.
        }

        $this->runs->setProbe(
            $run->id,
            $dataVersion?->snapshotTime === null ? null : Time::iso($dataVersion->snapshotTime),
            $dataVersion?->fingerprint,
            $profileHash,
        );
        $this->createChunks($run);
        $this->runs->setStatus($run->id, 'routing');

        return StepResult::CONTINUE;
    }

    private function nextPass(RunRecord $run, int $routeId, WaypointPlan $oldPlan, WaypointPlan $refined, int $pass): StepResult
    {
        return $this->db->transaction(function () use ($run, $routeId, $oldPlan, $refined, $pass): StepResult {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'routing') {
                return StepResult::CONTINUE;
            }
            $reuse = $this->indexChunks($this->chunks->forRun($run->id), $oldPlan);
            $nowIso = Time::iso($this->clock->now());
            $newSetId = $this->waypointSets->insert($routeId, 'refined', $refined, $nowIso);
            $this->runs->setWaypointSet($run->id, $newSetId);
            $summary = $fresh->summary;
            $summary['pass'] = $pass;
            unset($summary['reuse_run_id']);
            $this->runs->setSummary($run->id, $summary);
            $this->writeChunks($run->id, $refined, $reuse, $fresh, null);

            return StepResult::CONTINUE;
        });
    }

    private function createChunks(RunRecord $run): void
    {
        $set = $this->waypointSets->find($run->waypointSetId);
        if ($set === null) {
            throw new \LogicException('Waypoint set ' . $run->waypointSetId . ' missing.');
        }
        $reuseId = $run->summaryInt('reuse_run_id');
        $reuseRun = $reuseId > 0 ? $this->runs->find($reuseId) : null;
        $reuse = [];
        if ($reuseRun !== null) {
            $reusePlan = $this->waypointSets->find($reuseRun->waypointSetId)?->plan;
            $reuse = $this->indexChunks($this->chunks->forRun($reuseId), $reusePlan);
        }
        $this->writeChunks($run->id, $set->plan, $reuse, $run, $reuseRun);
    }

    /**
     * @param array<string,ChunkRecord> $reuse
     */
    private function writeChunks(int $runId, WaypointPlan $plan, array $reuse, RunRecord $run, ?RunRecord $reuseRun): void
    {
        $chunks = ChunkPlanner::chunks($plan, $this->chunkConfig);
        $this->chunks->deleteForRun($runId);
        $done = 0;
        foreach ($chunks as $chunk) {
            $previous = $reuse[self::chunkKey($plan, $chunk)] ?? null;
            if ($previous !== null && $previous->status === 'done' && $previous->geometry !== null
                && self::chunkReusable($previous, $reuseRun, $run)) {
                $this->chunks->insertDone($runId, $chunk->index, $chunk->startIndex, $chunk->endIndex, $previous);
                $done++;
            } else {
                $this->chunks->insertPending($runId, $chunk->index, $chunk->startIndex, $chunk->endIndex);
            }
        }
        $this->runs->setChunkCounts($runId, count($chunks), $done);
    }

    private function routeOrAdvance(RunRecord $run, Budget $budget): StepResult
    {
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted()) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Route gelöscht');

            return StepResult::CONTINUE;
        }
        if (!$this->ensureRoutingChunks($run, $route)) {
            return StepResult::CONTINUE;
        }
        $set = $this->waypointSets->find($run->waypointSetId);
        if ($set === null) {
            throw new \LogicException('Waypoint set missing.');
        }

        $result = $this->routing->step($run, $set->plan, $route->profile, $budget);
        if ($result !== null) {
            return $result;
        }

        $counts = $this->chunks->statusCounts($run->id);
        if ($counts['failed_transient'] > 0 || $counts['failed_routing'] > 0) {
            return $this->failTechnical($run, $route);
        }

        return $this->afterRouting($run, $route, $set->plan);
    }

    private function afterRouting(RunRecord $run, RouteRecord $route, WaypointPlan $plan): StepResult
    {
        $assembled = $this->assemble($run, $plan);
        $mode = $run->summaryString('mode') ?? 'auto';
        $pass = $run->summaryInt('pass');
        $gpx = WaypointPlanner::prepare(Polyline::decode($route->gpxGeometry), $this->planner);

        if ($mode === 'auto' && $pass === 0) {
            $projected = ReferenceBuilder::projectWaypoints($plan, $assembled);
            $refined = WaypointPlanner::refine($gpx, $assembled->track(), $projected, $this->planner) ?? $projected;
            $refined = WaypointPlanner::markSuspicious($refined, WaypointPlanner::divergences($gpx, $assembled->track(), $this->planner));

            return $this->nextPass($run, $route->id, $plan, $refined, 1);
        }

        if ($mode === 'auto' && $pass > 0 && $pass < $this->planner->maxRefineIterations) {
            $refined = WaypointPlanner::refine($gpx, $assembled->track(), $plan, $this->planner);
            if ($refined !== null) {
                $refined = WaypointPlanner::markSuspicious($refined, WaypointPlanner::divergences($gpx, $assembled->track(), $this->planner));

                return $this->nextPass($run, $route->id, $plan, $refined, $pass + 1);
            }
        }

        return $this->finalize($run, $route, $plan, $assembled, $gpx);
    }

    private function finalize(RunRecord $run, RouteRecord $route, WaypointPlan $plan, AssembledRoute $assembled, Track $gpx): StepResult
    {
        $nowIso = Time::iso($this->clock->now());
        $fresh = $this->runs->find($run->id) ?? $run;
        $divergences = WaypointPlanner::divergences($gpx, $assembled->track(), $this->planner);
        $chunks = [];
        foreach ($assembled->chunkSpans as $i => $span) {
            $chunk = ChunkPlanner::chunks($plan, $this->chunkConfig)[$i];
            $chunks[] = [
                'index' => $chunk->index,
                'wp_from' => $chunk->startIndex,
                'wp_to' => $chunk->endIndex,
                'ref_from_m' => round($span->startM, 1),
                'ref_to_m' => round($span->endM, 1),
                'gpx_length_m' => round($chunk->gpxLengthM, 1),
                'oversized' => $chunk->oversized ? 1 : 0,
            ];
        }

        $this->db->transaction(function () use ($run, $route, $fresh, $assembled, $chunks, $divergences, $nowIso): void {
            $this->references->insertCandidate(new NewReference(
                $route->id,
                $fresh->waypointSetId,
                Polyline::encode($assembled->geometry),
                $assembled->geometryLengthM(),
                Row::encode($chunks),
                Row::encode(array_map(static fn ($s) => $s->toArray(), $assembled->waySegments)),
                Row::encode(array_map(static fn (WaypointSnap $s) => $s->toArray(), $assembled->snaps)),
                Row::encode(array_map(static fn ($d) => $d->toArray(), $divergences)),
                $assembled->engineVersion,
                $route->profile,
                $fresh->profileHash,
                $fresh->dataTimestamp,
                $fresh->dataFingerprint,
                $run->id,
                $nowIso,
            ));
            $this->runs->saveResult(
                $run->id,
                Polyline::encode($assembled->geometry),
                $assembled->geometryLengthM(),
                Row::encode(array_map(static fn (WaypointSnap $s) => $s->toArray(), $assembled->snaps)),
                $assembled->engineVersion,
                null,
            );
            $this->runs->finish($run->id, 'completed', $nowIso);
            if (!in_array($route->status, ['active', 'paused'], true)) {
                $this->routes->setStatus($route->id, 'awaiting_confirmation', $nowIso);
            }
        });
        $this->logger->info('setup candidate ready', ['route' => $route->id, 'run' => $run->id]);

        return StepResult::CONTINUE;
    }

    private function failTechnical(RunRecord $run, RouteRecord $route): StepResult
    {
        $nowIso = Time::iso($this->clock->now());
        $this->runs->finish($run->id, 'failed_technical', $nowIso, 'TECHNICAL', 'Setup-Routing fehlgeschlagen');
        if (!in_array($route->status, ['active', 'paused'], true)) {
            $this->routes->setStatus($route->id, 'setup_failed', $nowIso);
        }
        $this->logger->warning('setup failed', ['route' => $route->id, 'run' => $run->id]);

        return StepResult::CONTINUE;
    }

    private function assemble(RunRecord $run, WaypointPlan $plan): AssembledRoute
    {
        $chunks = ChunkPlanner::chunks($plan, $this->chunkConfig);
        $results = [];
        foreach ($this->chunks->forRun($run->id) as $chunk) {
            if ($chunk->status !== 'done' || $chunk->geometry === null) {
                throw new \LogicException('Cannot assemble an incomplete setup run.');
            }
            $results[] = RoutingStep::resultOf($chunk);
        }

        return ReferenceBuilder::assemble($results, $plan, $chunks);
    }

    /**
     * Confirms a candidate (section 5.5). Requires the reviewed checkbox.
     *
     * @throws ValidationException
     */
    public function confirm(int $routeId, int $referenceId, bool $reviewed): void
    {
        if (!$reviewed) {
            throw new ValidationException('Bitte bestätigen Sie, dass Sie die Referenz geprüft haben.');
        }
        $this->db->transaction(function () use ($routeId, $referenceId): void {
            $route = $this->requireEditable($routeId);
            $candidate = $this->references->find($referenceId);
            if ($candidate === null || $candidate->routeId !== $routeId || $candidate->status !== 'candidate') {
                throw new ValidationException('Der Referenzkandidat wurde nicht gefunden.');
            }
            $active = $this->runs->activeForRoute($routeId);
            if ($active !== null && $active->isSetup()) {
                throw new ValidationException('Ein Setup-Lauf läuft noch; bitte warten.');
            }
            $now = $this->clock->now();
            $nowIso = Time::iso($now);
            $this->runs->cancelActiveChecks($routeId, $nowIso);
            $this->references->supersedeConfirmed($routeId, $candidate->id);
            $this->findings->supersedeForReference($routeId, $candidate->id);
            $this->references->markConfirmed($candidate->id, $nowIso);
            $next = $this->scheduler->firstCheckAfterConfirmation($route->checkIntervalDays);
            $this->routes->activate($routeId, $candidate->id, Time::iso($next), $nowIso);
            $this->logger->info('reference confirmed', ['route' => $routeId, 'reference' => $candidate->id]);
        });
    }

    /**
     * Validates and stores a manually edited waypoint plan, then starts a setup run.
     *
     * @param list<array{lat:float,lon:float,locked?:bool}> $points
     * @throws ValidationException
     */
    public function saveWaypoints(int $routeId, array $points): int
    {
        $route = $this->requireEditable($routeId);
        if (count($points) < 2) {
            throw new ValidationException('Mindestens Start- und Endpunkt sind nötig.');
        }
        $gpx = WaypointPlanner::prepare(Polyline::decode($route->gpxGeometry), $this->planner);
        $projection = Projection::forPoints($gpx->points);
        $index = new SegmentIndex($projection->toXyAll($gpx->points));
        $trackLen = $gpx->length();
        $lastIndex = count($points) - 1;
        $closedLoop = $lastIndex >= 2
            && Haversine::distance(
                new LatLon((float) $points[0]['lat'], (float) $points[0]['lon']),
                new LatLon((float) $points[$lastIndex]['lat'], (float) $points[$lastIndex]['lon']),
            ) < 300.0;
        $waypoints = [];
        $previous = -INF;
        foreach ($points as $i => $row) {
            $lat = (float) ($row['lat'] ?? 0);
            $lon = (float) ($row['lon'] ?? 0);
            if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                throw new ValidationException('Ungültige Koordinaten.');
            }
            $point = new LatLon($lat, $lon);
            $hit = $index->nearestBruteForce($projection->toXy($point));
            if ($hit === null || $hit->distance > 1000.0) {
                throw new ValidationException('Ein Stützpunkt liegt zu weit vom GPX-Track entfernt.');
            }
            if ($closedLoop && $i === 0) {
                $gpxPos = 0.0;
            } elseif ($closedLoop && $i === $lastIndex) {
                $gpxPos = $trackLen;
            } elseif ($closedLoop) {
                $remaining = $lastIndex - $i;
                $minS = max(0.0, $previous + 10.0);
                $maxS = max($minS, $trackLen - $remaining * 10.0);
                $gpxPos = self::forwardGpxPosition($gpx, $index, $projection, $point, $minS, $maxS);
            } else {
                $gpxPos = $gpx->positionOnSegment($hit->segment, $hit->t);
                if ($gpxPos < $previous) {
                    $gpxPos = $previous;
                }
            }
            $locked = $i === 0 || $i === $lastIndex || !empty($row['locked']);
            $waypoints[] = new Waypoint($point, $gpxPos, null, $locked);
            $previous = $gpxPos;
        }
        if ($closedLoop) {
            if (Haversine::distance($waypoints[0]->point, $gpx->points[0]) > 500.0) {
                throw new ValidationException('Der Rundkurs-Start muss nahe am GPX-Track liegen.');
            }
        } elseif (Haversine::distance($waypoints[0]->point, $gpx->points[0]) > 500.0
            || Haversine::distance($waypoints[$lastIndex]->point, $gpx->points[$gpx->count() - 1]) > 500.0) {
            throw new ValidationException('Start und Ende müssen nahe am GPX-Track liegen.');
        }

        return $this->start($routeId, 'manual', new WaypointPlan($waypoints));
    }

    /**
     * Nearest foot point on the GPX track with s in [minS, maxS] (closed loops avoid snapping to the wrong lap).
     */
    private static function forwardGpxPosition(
        Track $gpx,
        SegmentIndex $index,
        Projection $projection,
        LatLon $point,
        float $minS,
        float $maxS,
    ): float {
        $xy = $projection->toXy($point);
        $bestS = null;
        $bestDist = INF;
        foreach ($index->within($xy, min(2500.0, max(500.0, $gpx->length()))) as $hit) {
            $s = $gpx->positionOnSegment($hit->segment, $hit->t);
            if ($s < $minS - 50.0 || $s > $maxS + 50.0) {
                continue;
            }
            if ($hit->distance < $bestDist) {
                $bestDist = $hit->distance;
                $bestS = max($minS, min($maxS, $s));
            }
        }
        if ($bestS !== null) {
            return $bestS;
        }
        $hit = $index->nearestBruteForce($xy);
        if ($hit !== null && $hit->distance <= 1000.0) {
            $s = $gpx->positionOnSegment($hit->segment, $hit->t);
            if ($s >= $minS && $s <= $maxS) {
                return $s;
            }
        }

        return min($maxS, $minS + max(50.0, ($maxS - $minS) * 0.5));
    }

    private function requireEditable(int $routeId): RouteRecord
    {
        $route = $this->routes->find($routeId);
        if ($route === null || $route->isDeleted()) {
            throw new ValidationException('Die Route wurde nicht gefunden.');
        }

        return $route;
    }

    /**
     * @param list<ChunkRecord> $chunks
     * @return array<string,ChunkRecord>
     */
    private function indexChunks(array $chunks, ?WaypointPlan $plan): array
    {
        if ($plan === null) {
            return [];
        }
        $out = [];
        foreach ($chunks as $chunk) {
            $out[self::chunkKey($plan, new Chunk($chunk->chunkIndex, $chunk->wpFrom, $chunk->wpTo, 0.0))] = $chunk;
        }

        return $out;
    }

    private static function chunkKey(WaypointPlan $plan, Chunk $chunk): string
    {
        $parts = [];
        for ($i = $chunk->startIndex; $i <= $chunk->endIndex; $i++) {
            $p = $plan->waypoints[$i]->point;
            $parts[] = sprintf('%.6F,%.6F', $p->lat, $p->lon);
        }

        return implode('|', $parts);
    }

    private function ensureRoutingChunks(RunRecord $run, RouteRecord $route): bool
    {
        $chunks = $this->chunks->forRun($run->id);
        if ($chunks !== []) {
            return true;
        }
        if ($run->chunksTotal > 0) {
            $this->failTechnical($run, $route);

            return false;
        }
        $set = $this->waypointSets->find($run->waypointSetId);
        if ($set === null) {
            $this->failTechnical($run, $route);

            return false;
        }
        $reuseId = $run->summaryInt('reuse_run_id');
        $reuseRun = $reuseId > 0 ? $this->runs->find($reuseId) : null;
        $reuse = [];
        if ($reuseRun !== null) {
            $reusePlan = $this->waypointSets->find($reuseRun->waypointSetId)?->plan;
            $reuse = $this->indexChunks($this->chunks->forRun($reuseId), $reusePlan);
        }
        $this->writeChunks($run->id, $set->plan, $reuse, $run, $reuseRun);

        return $this->chunks->forRun($run->id) !== [];
    }

    private static function chunkReusable(ChunkRecord $chunk, ?RunRecord $reuseRun, RunRecord $current): bool
    {
        if ($reuseRun === null || $reuseRun->dataFingerprint === null || $reuseRun->dataFingerprint === '') {
            return false;
        }
        if ($current->dataFingerprint !== null && $current->dataFingerprint !== ''
            && $reuseRun->dataFingerprint !== $current->dataFingerprint) {
            return false;
        }
        if ($current->profileHash !== null && $reuseRun->profileHash !== null
            && $reuseRun->profileHash !== $current->profileHash) {
            return false;
        }
        if ($chunk->engineVersion !== '' && $reuseRun->engineVersion !== null && $reuseRun->engineVersion !== ''
            && strcasecmp($reuseRun->engineVersion, (string) $chunk->engineVersion) !== 0) {
            return false;
        }

        return true;
    }
}
