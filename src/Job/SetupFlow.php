<?php

declare(strict_types=1);

namespace App\Job;

use App\Db\Database;
use App\Finding\FindingService;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\SegmentIndex;
use App\Geo\Track;
use App\Net\BudgetExceeded;
use App\Planning\AssembledRoute;
use App\Routing\RoutingProvider;
use App\Planning\ChunkConfig;
use App\Planning\ChunkPlanner;
use App\Planning\PlannerConfig;
use App\Planning\ReferenceBuilder;
use App\Planning\Waypoint;
use App\Planning\WaypointPlan;
use App\Planning\WaypointPlanner;
use App\Planning\WaypointSnap;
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
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use App\Support\ValidationException;
use Throwable;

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
        private readonly RunGuards $guards,
    ) {
    }

    /**
     * Starts a setup run. Modes: auto (plan from GPX) or manual (given plan).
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

            if ($mode === 'auto') {
                $track = WaypointPlanner::prepare(Polyline::decode($route->gpxGeometry), $this->planner);
                $waypointPlan = WaypointPlanner::plan($track, $this->planner);
            } elseif ($mode === 'manual') {
                if ($plan === null || $plan->count() < 2) {
                    throw new ValidationException('Mindestens Start- und Endpunkt sind nötig.');
                }
                $waypointPlan = $plan;
            } else {
                throw new ValidationException('Unbekannter Setup-Modus.');
            }

            $summary = ['mode' => $mode, 'pass' => 0, 'phase' => 'route'];
            $runId = $this->runs->insert(
                $routeId,
                null,
                'setup',
                'setup',
                $waypointPlan->toJson(),
                $nowIso,
                $summary,
            );
            if (!in_array($route->status, ['active', 'paused'], true)) {
                $this->routes->setStatus($routeId, 'setup_running', $nowIso);
            }
            $this->logger->info('setup started', ['route' => $routeId, 'run' => $runId, 'mode' => $mode]);

            return $runId;
        });
    }

    public function step(RunRecord $run, Budget $budget): StepResult
    {
        if ($this->guards->abortIfExpired($run)) {
            return StepResult::CONTINUE;
        }

        return match ($run->status) {
            'waiting' => $this->beginRouting($run),
            'running' => $this->routeOrAdvance($run, $budget),
            default => StepResult::YIELD,
        };
    }

    private function beginRouting(RunRecord $run): StepResult
    {
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted()) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Route gelöscht');

            return StepResult::CONTINUE;
        }
        if (!$this->runs->tryAdvanceStatus($run->id, 'waiting', 'running', Time::iso($this->clock->now()))) {
            return $this->runs->isActive($run->id) ? StepResult::YIELD : StepResult::CONTINUE;
        }
        $this->createChunks($run);

        return StepResult::CONTINUE;
    }

    private function nextPass(RunRecord $run, int $routeId, WaypointPlan $refined, int $pass): StepResult
    {
        return $this->db->transaction(function () use ($run, $refined, $pass): StepResult {
            $fresh = $this->runs->find($run->id);
            if ($fresh === null || $fresh->status !== 'running') {
                return StepResult::CONTINUE;
            }
            $nowIso = Time::iso($this->clock->now());
            $this->waypointSets->writeRunWaypoints($run->id, $refined);
            $summary = $fresh->summary;
            $summary['pass'] = $pass;
            $this->runs->setSummary($run->id, $summary);
            $this->writeChunks($run->id, $refined);

            return StepResult::CONTINUE;
        });
    }

    private function createChunks(RunRecord $run): void
    {
        $plan = $this->waypointSets->planForRun($run->id);
        $this->writeChunks($run->id, $plan);
    }

    private function writeChunks(int $runId, WaypointPlan $plan): void
    {
        $chunks = ChunkPlanner::chunks($plan, $this->chunkConfig);
        $this->chunks->deleteForRun($runId);
        foreach ($chunks as $chunk) {
            $this->chunks->insertPending($runId, $chunk->index, $chunk->startIndex, $chunk->endIndex);
        }
        $this->runs->setChunkCounts($runId, count($chunks), 0);
    }

    private function routeOrAdvance(RunRecord $run, Budget $budget): StepResult
    {
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted()) {
            $this->runs->cancel($run->id, Time::iso($this->clock->now()), 'Route gelöscht');

            return StepResult::CONTINUE;
        }
        if (!$this->ensureRoutingChunks($run)) {
            return StepResult::CONTINUE;
        }
        $plan = $this->waypointSets->planForRun($run->id);

        $result = $this->routing->step($run, $plan, $route->profile, $budget);
        if ($result === StepResult::STOP) {
            $summary = $run->summary;
            $summary['waiting_for_budget'] = true;
            $this->runs->setSummary($run->id, $summary);

            return StepResult::STOP;
        }
        if ($result !== null) {
            return $result;
        }

        $counts = $this->chunks->statusCounts($run->id);
        if ($counts['failed'] > 0 || $counts['no_route'] > 0) {
            return $this->failTechnical($run, $route);
        }

        return $this->afterRouting($run, $route, $plan);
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

            return $this->nextPass($run, $route->id, $refined, 1);
        }

        if ($mode === 'auto' && $pass > 0 && $pass < $this->planner->maxRefineIterations) {
            $refined = WaypointPlanner::refine($gpx, $assembled->track(), $plan, $this->planner);
            if ($refined !== null) {
                $refined = WaypointPlanner::markSuspicious($refined, WaypointPlanner::divergences($gpx, $assembled->track(), $this->planner));

                return $this->nextPass($run, $route->id, $refined, $pass + 1);
            }
        }

        try {
            return $this->finalize($run, $route, $plan, $assembled, $gpx);
        } catch (Throwable $e) {
            $this->guards->recordLocalFailure($run, 'Setup-Abschluss fehlgeschlagen');

            return StepResult::CONTINUE;
        }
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

        $profileHash = $this->profileHash($route, $fresh);
        $waypointsJson = $this->waypointSets->planForRun($run->id)->toJson();
        $this->db->transaction(function () use ($run, $route, $assembled, $chunks, $divergences, $nowIso, $profileHash, $waypointsJson): void {
            $this->references->insertCandidate(new NewReference(
                $route->id,
                $waypointsJson,
                Polyline::encode($assembled->geometry),
                $assembled->geometryLengthM(),
                Row::encode($chunks),
                Row::encode(array_map(static fn ($s) => $s->toArray(), $assembled->waySegments)),
                Row::encode(array_map(static fn (WaypointSnap $s) => $s->toArray(), $assembled->snaps)),
                Row::encode(array_map(static fn ($d) => $d->toArray(), $divergences)),
                $assembled->engineVersion,
                $route->profile,
                $profileHash,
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
        $this->runs->finish($run->id, 'failed', $nowIso, 'TECHNICAL', 'Setup-Routing fehlgeschlagen');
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

    /** @param list<array{lat:float,lon:float,locked?:bool}> $points */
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

    private function ensureRoutingChunks(RunRecord $run): bool
    {
        if ($this->chunks->forRun($run->id) !== []) {
            return true;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null) {
            return false;
        }
        if ($run->chunksTotal > 0) {
            $this->failTechnical($run, $route);

            return false;
        }
        try {
            $this->createChunks($run);
        } catch (\Throwable) {
            $this->failTechnical($run, $route);

            return false;
        }

        return $this->chunks->forRun($run->id) !== [];
    }

    private function profileHash(RouteRecord $route, RunRecord $run): ?string
    {
        if ($run->profileHash !== null && $run->profileHash !== '') {
            return $run->profileHash;
        }
        try {
            $hash = $this->provider->profileHash($route->profile);
            $this->runs->setProbe($run->id, $hash);

            return $hash;
        } catch (BudgetExceeded) {
            return null;
        }
    }
}