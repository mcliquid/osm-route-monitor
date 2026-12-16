<?php

declare(strict_types=1);

namespace App\Job;

use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Net\BudgetExceeded;
use App\Notify\Notifier;
use App\Planning\WaypointPlan;
use App\Repository\ChunkRecord;
use App\Repository\ChunkRepository;
use App\Repository\Row;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Routing\ErrorClass;
use App\Routing\RoutingException;
use App\Routing\RoutingProvider;
use App\Routing\RoutingRequest;
use App\Routing\RoutingResult;
use App\Routing\WaySegment;
use App\Net\Backoff;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;

/**
 * The "routing" step shared by setup and check runs (SPECIFICATION sections 9 and 10): one chunk = one request.
 *
 * Chunk states: 'pending' (possibly with next_attempt_at and the error_class of the last attempt), 'done',
 * 'failed_transient' (attempts exhausted or blocked) and 'failed_routing' (routing failure confirmed by one retry).
 */
final class RoutingStep
{
    public const ROUTING_FAILURE_RETRY_S = 900;

    public function __construct(
        private readonly ChunkRepository $chunks,
        private readonly RunRepository $runs,
        private readonly RoutingProvider $provider,
        private readonly Clock $clock,
        private readonly Backoff $backoff,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
        private readonly int $maxAttempts,
    ) {
    }

    /**
     * Executes one unit: route the next due chunk, or report that the routing phase is over.
     *
     * @return StepResult|null null = all chunks are final (the caller moves on to comparing)
     */
    public function step(RunRecord $run, WaypointPlan $plan, string $profile, Budget $budget): ?StepResult
    {
        $now = $this->clock->now();
        $chunk = $this->chunks->nextRoutable($run->id, Time::iso($now));
        if ($chunk === null) {
            return $this->chunks->statusCounts($run->id)['pending'] > 0 ? StepResult::YIELD : null;
        }
        if ($chunk->attempts >= $this->maxAttempts) {
            // A request was started but never finished (PHP limit, crash): the attempts are used up.
            $this->chunks->markFailed($chunk->id, 'failed_transient', $chunk->errorClass ?? ErrorClass::NETWORK->value, $chunk->httpStatus, $chunk->errorMessage ?? 'Abgebrochen', null);

            return StepResult::CONTINUE;
        }
        if (!$budget->allowsRequest()) {
            return StepResult::STOP;
        }

        $this->chunks->beginAttempt($chunk->id);
        try {
            $result = $this->provider->route(new RoutingRequest(self::points($plan, $chunk), $profile));
        } catch (BudgetExceeded) {
            $this->chunks->undoAttempt($chunk->id);

            return StepResult::STOP;
        } catch (RoutingException $e) {
            return $this->failed($run, $chunk, $e);
        }

        $this->chunks->markDone(
            $chunk->id,
            Polyline::encode($result->geometry),
            Row::encode(array_map(static fn (WaySegment $s): array => $s->toArray(), self::haversineSegments($result))),
            $result->engineVersion,
            $result->durationMs,
        );
        $counts = $this->chunks->statusCounts($run->id);
        $this->runs->setChunkCounts($run->id, array_sum($counts), $counts['done']);

        return StepResult::CONTINUE;
    }

    private function failed(RunRecord $run, ChunkRecord $chunk, RoutingException $e): StepResult
    {
        $now = $this->clock->now();
        $attempts = $chunk->attempts + 1;
        $context = ['run' => $run->id, 'chunk' => $chunk->chunkIndex, 'class' => $e->class->value, 'status' => $e->httpStatus];

        switch ($e->class) {
            case ErrorClass::LIMIT_REACHED:
            case ErrorClass::CIRCUIT_OPEN:
                $this->chunks->undoAttempt($chunk->id);
                $until = $now->modify('+' . max(60, $e->retryAfterSeconds ?? 3600) . ' seconds');
                $this->chunks->deferPending($run->id, Time::iso($until));
                $this->logger->warning('routing deferred', $context + ['until' => Time::iso($until)]);
                if ($e->class === ErrorClass::LIMIT_REACHED) {
                    $this->notifier->queueTechnicalAlert('limit_reached', 'Das eigene Tageslimit für Routing-Anfragen ist erreicht. Laufende Prüfungen werden am nächsten Tag fortgesetzt.');
                }

                return StepResult::YIELD;

            case ErrorClass::ROUTING_FAILURE:
                if ($chunk->errorClass === ErrorClass::ROUTING_FAILURE->value) {
                    $this->chunks->markFailed($chunk->id, 'failed_routing', $e->class->value, $e->httpStatus, $e->getMessage(), null);
                } elseif ($attempts >= $this->maxAttempts) {
                    // Not confirmed by a retry: stays technical, never a finding.
                    $this->chunks->markFailed($chunk->id, 'failed_transient', $e->class->value, $e->httpStatus, $e->getMessage(), null);
                } else {
                    $this->chunks->markFailed($chunk->id, 'pending', $e->class->value, $e->httpStatus, $e->getMessage(), Time::iso($now->modify('+' . self::ROUTING_FAILURE_RETRY_S . ' seconds')));
                }
                $this->logger->info('routing failure', $context);

                return StepResult::CONTINUE;

            default:
                if ($e->class->isFatalForProvider() || $attempts >= $this->maxAttempts) {
                    $this->chunks->markFailed($chunk->id, 'failed_transient', $e->class->value, $e->httpStatus, $e->getMessage(), null);
                } else {
                    $delay = max($this->backoff->delaySeconds($attempts), $e->retryAfterSeconds ?? 0);
                    $this->chunks->markFailed($chunk->id, 'pending', $e->class->value, $e->httpStatus, $e->getMessage(), Time::iso($now->modify('+' . $delay . ' seconds')));
                }
                $this->logger->warning('routing error', $context);

                return $e->class->isFatalForProvider() ? StepResult::YIELD : StepResult::CONTINUE;
        }
    }

    /** @return list<LatLon> */
    public static function points(WaypointPlan $plan, ChunkRecord $chunk): array
    {
        $points = [];
        for ($i = $chunk->wpFrom; $i <= $chunk->wpTo; $i++) {
            $points[] = $plan->waypoints[$i]->point;
        }

        return $points;
    }

    /**
     * Way segments are stored on the Haversine axis of the chunk geometry, so a stored chunk can later be turned
     * back into a RoutingResult whose length is the geometry length (scale 1 in ReferenceBuilder).
     *
     * @return list<WaySegment>
     */
    private static function haversineSegments(RoutingResult $result): array
    {
        $own = Haversine::length($result->geometry);
        $scale = $result->lengthM > 0.0 && $own > 0.0 ? $own / $result->lengthM : 1.0;
        if ($scale < 0.5 || $scale > 2.0) {
            $scale = 1.0;
        }

        return array_map(static fn (WaySegment $s): WaySegment => new WaySegment($s->fromM * $scale, $s->toM * $scale, $s->waytags), $result->waySegments);
    }

    /** A stored done chunk as routing result (geometry length as length, see haversineSegments). */
    public static function resultOf(ChunkRecord $chunk): RoutingResult
    {
        $geometry = Polyline::decode((string) $chunk->geometry);
        $segments = [];
        foreach (Row::json(['s' => $chunk->waySegments], 's') as $row) {
            if (is_array($row)) {
                $segments[] = WaySegment::fromArray($row);
            }
        }

        return new RoutingResult($geometry, Haversine::length($geometry), $segments, (string) $chunk->engineVersion, (int) $chunk->durationMs, 0);
    }
}
