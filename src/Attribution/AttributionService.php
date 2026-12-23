<?php

declare(strict_types=1);

namespace App\Attribution;

use App\App\Config;
use App\Geo\BoundingBox;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Job\Budget;
use App\Job\StepResult;
use App\Net\Backoff;
use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Repository\AttributionRepository;
use App\Repository\DeviationRecord;
use App\Repository\DeviationRepository;
use App\Repository\FindingRepository;
use App\Repository\HttpCacheRepository;
use App\Repository\ReferenceRecord;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use DateTimeImmutable;

/**
 * Cause attribution for a deviation (SPECIFICATION section 11).
 */
final class AttributionService
{
    private const CACHE_TTL_S = 2592000; // 30 days
    private const CHANGESET_STATE = 'changeset_fetch';

    public function __construct(
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly PoliteHttp $http,
        private readonly HttpCacheRepository $cache,
        private readonly AttributionRepository $attributions,
        private readonly DeviationRepository $deviations,
        private readonly FindingRepository $findings,
        private readonly RunRepository $runs,
        private readonly OsmApiClient $osmApi,
        private readonly Backoff $backoff,
        private readonly Logger $logger,
    ) {
    }

    /** Creates a pending attribution for a deviation that needs one (idempotent). */
    public function createForDeviation(int $deviationId, RunRecord $run, ReferenceRecord $reference): void
    {
        $deviation = $this->deviations->find($deviationId);
        if ($deviation === null) {
            return;
        }
        $kinds = ['detour', 'waypoint_shift', 'routing_failure'];
        if ($this->config->bool('attribution.for_geometry_shift')) {
            $kinds[] = 'geometry_shift';
        }
        if (!in_array($deviation->kind, $kinds, true)) {
            return;
        }
        if (!$this->config->bool('attribution.enabled')) {
            $this->attributions->insertIfMissing($deviationId, 'skipped_disabled', Time::iso($this->clock->now()), Time::iso($this->clock->now()), '[]', '', 'Ursachenermittlung deaktiviert');

            return;
        }

        [$t1, $t2] = $this->window($run, $reference, $deviation);
        $box = $this->bbox($deviation);
        if ($box === null) {
            $this->attributions->insertIfMissing($deviationId, 'skipped_limit', $t1, $t2, $deviation->bbox, '', 'Bereich zu groß für automatische Analyse');

            return;
        }
        $bboxJson = $box->toJson();
        $hash = OverpassQuery::hash($bboxJson, $t1, $t2);
        $this->attributions->insertIfMissing($deviationId, 'pending', $t1, $t2, $bboxJson, $hash);
    }

    /**
     * One attribution unit: Overpass query or the next changeset. null = nothing left for this run.
     */
    public function step(RunRecord $run, Budget $budget): ?StepResult
    {
        $waitHours = $this->config->int('attribution.wait_hours');
        $started = $run->startedAt !== null ? Time::parse($run->startedAt) : $this->clock->now();
        if ($this->clock->now() > $started->modify('+' . $waitHours . ' hours')) {
            $this->attributions->failPending($run->id, 'Zeitlimit für Ursachenermittlung überschritten');
            $this->setLikelyCauses($run);

            return null;
        }

        $attribution = $this->attributions->nextPending($run->id, Time::iso($this->clock->now()));
        if ($attribution === null) {
            if ($this->attributions->pendingCount($run->id) === 0) {
                $this->setLikelyCauses($run);

                return null;
            }

            return StepResult::YIELD;
        }

        $summary = $run->summary;
        $fetch = is_array($summary[self::CHANGESET_STATE] ?? null) ? $summary[self::CHANGESET_STATE] : null;
        if (is_array($fetch) && (int) ($fetch['attribution_id'] ?? 0) === $attribution->id) {
            return $this->fetchNextChangeset($run, $attribution->id, $fetch, $budget);
        }

        if ($attribution->fetchedAt !== null) {
            return $this->beginChangesets($run, $attribution->id, $budget);
        }

        $reuse = $attribution->queryHash !== '' ? $this->attributions->doneWithHash($attribution->queryHash, $attribution->id) : null;
        if ($reuse !== null) {
            $this->attributions->deleteCandidates($attribution->id);
            $this->attributions->copyCandidates($reuse->id, $attribution->id);
            $this->attributions->markFetched($attribution->id, Time::iso($this->clock->now()));
            $this->attributions->finish($attribution->id, 'done');

            return StepResult::CONTINUE;
        }

        if (!$budget->allowsRequest()) {
            return StepResult::STOP;
        }

        return $this->fetchOverpass($run, $attribution, $budget);
    }

    /** @return array{0:string,1:string} */
    private function window(RunRecord $run, ReferenceRecord $reference, DeviationRecord $deviation): array
    {
        $t1Base = $reference->dataTimestamp ?? $reference->createdAt;
        foreach ($this->runs->completedChecks($run->routeId, $reference->id, $run->id) as $previous) {
            if ($previous->flag('partial') || $previous->dataTimestamp === null) {
                continue;
            }
            if (in_array($previous->outcome, ['deviations', 'routing_failure'], true)) {
                continue;
            }
            if ($previous->status !== 'completed') {
                continue;
            }
            $t1Base = $previous->dataTimestamp;
            break;
        }
        $t1 = Time::parse($t1Base)->modify('-' . $this->config->int('attribution.t1_margin_hours') . ' hours');
        $t2Base = $run->dataTimestamp !== null ? Time::parse($run->dataTimestamp) : $this->clock->now();
        $t2 = $t2Base->modify('+' . $this->config->int('attribution.t2_margin_hours') . ' hours');
        if ($t2 > $this->clock->now()) {
            $t2 = $this->clock->now();
        }
        if ($t1 >= $t2) {
            $t1 = $t2->modify('-1 hour');
        }

        return [Time::iso($t1), Time::iso($t2)];
    }

    private function bbox(DeviationRecord $deviation): ?BoundingBox
    {
        $ref = $deviation->refPart === '' ? [] : Polyline::decode($deviation->refPart);
        $cur = $deviation->curPart === '' ? [] : Polyline::decode($deviation->curPart);
        $max = $this->config->float('attribution.max_bbox_deg2');
        $buffer = $this->config->float('attribution.bbox_buffer_m');

        $full = self::boxOf([...$ref, ...$cur], $buffer);
        if ($full !== null && self::areaDeg2($full) <= $max) {
            return $full;
        }
        $reduced = self::boxOf($ref, $buffer);
        if ($cur !== []) {
            $ends = [reset($cur), end($cur)];
            $endBox = self::boxOf(array_values(array_filter($ends)), 500.0);
            if ($reduced !== null && $endBox !== null) {
                $reduced = self::union($reduced, $endBox);
            } elseif ($endBox !== null) {
                $reduced = $endBox;
            }
        }
        if ($reduced === null || self::areaDeg2($reduced) > $max) {
            return null;
        }

        return $reduced;
    }

    /** @param list<LatLon> $points */
    private static function boxOf(array $points, float $bufferM): ?BoundingBox
    {
        if ($points === []) {
            return null;
        }

        return BoundingBox::fromPoints($points)->buffered($bufferM);
    }

    private static function union(BoundingBox $a, BoundingBox $b): BoundingBox
    {
        return new BoundingBox(
            min($a->minLat, $b->minLat),
            min($a->minLon, $b->minLon),
            max($a->maxLat, $b->maxLat),
            max($a->maxLon, $b->maxLon),
        );
    }

    private static function areaDeg2(BoundingBox $box): float
    {
        return max(0.0, $box->maxLat - $box->minLat) * max(0.0, $box->maxLon - $box->minLon);
    }

    private function fetchOverpass(RunRecord $run, \App\Repository\AttributionRecord $attribution, Budget $budget): StepResult
    {
        $box = $attribution->box();
        if ($box === null) {
            $this->attributions->finish($attribution->id, 'skipped_limit', 'Ungültige BBox');

            return StepResult::CONTINUE;
        }
        $query = OverpassQuery::build(
            $attribution->t1,
            $attribution->t2,
            $box,
            $this->config->int('overpass.timeout_s'),
            $this->config->int('overpass.maxsize'),
        );
        $cacheKey = 'overpass:' . $attribution->queryHash;
        $now = $this->clock->now();
        $body = $this->cache->get($cacheKey, $now);

        if ($body === null) {
            try {
                $response = $this->http->request(
                    NetPolicy::OVERPASS,
                    NetPolicy::OVERPASS,
                    'POST',
                    $this->config->string('overpass.url'),
                    ['Content-Type' => 'application/x-www-form-urlencoded'],
                    http_build_query(['data' => $query]),
                    $this->config->int('overpass.timeout_s'),
                );
            } catch (BudgetExceeded) {
                return StepResult::STOP;
            } catch (LimitReached $e) {
                $this->attributions->defer($attribution->id, Time::iso($e->retryAt));

                return StepResult::YIELD;
            } catch (CircuitOpen $e) {
                $this->attributions->defer($attribution->id, Time::iso($e->until));

                return StepResult::YIELD;
            } catch (NetworkException $e) {
                return $this->retryAttribution($attribution, $e->getMessage());
            }
            if ($response->status === 429 || $response->status >= 500) {
                return $this->retryAttribution($attribution, 'Overpass HTTP ' . $response->status, $response->status === 429);
            }
            if ($response->status !== 200) {
                $this->attributions->finish($attribution->id, 'failed', 'Overpass HTTP ' . $response->status);

                return StepResult::CONTINUE;
            }
            $body = $response->body;
            if (!AdiffParser::isUsableAdiff($body)) {
                $this->attributions->finish($attribution->id, 'failed', 'Overpass-Antwort unbrauchbar (remark oder ohne Aktionen)');

                return StepResult::CONTINUE;
            }
            $this->cache->put($cacheKey, 'overpass', $body, $now, self::CACHE_TTL_S);
        } elseif (!AdiffParser::isUsableAdiff($body)) {
            $this->cache->remove($cacheKey);
            $this->attributions->finish($attribution->id, 'failed', 'Gecachte Overpass-Antwort unbrauchbar');

            return StepResult::CONTINUE;
        }

        $deviation = $this->deviations->find($attribution->deviationId);
        if ($deviation === null) {
            $this->attributions->finish($attribution->id, 'failed', 'Abweichung fehlt');

            return StepResult::CONTINUE;
        }
        try {
            $candidates = CandidateRanker::rank(
                AdiffParser::each($body),
                $deviation->refPart,
                $deviation->curPart,
                $this->config->int('attribution.max_candidates'),
            );
        } catch (\Throwable $e) {
            $this->attributions->finish($attribution->id, 'failed', $e->getMessage());

            return StepResult::CONTINUE;
        }
        $this->attributions->deleteCandidates($attribution->id);
        foreach ($candidates as $candidate) {
            $this->attributions->insertCandidate($attribution->id, $candidate);
        }
        $this->attributions->markFetched($attribution->id, Time::iso($now));

        return $this->beginChangesets($run, $attribution->id, $budget);
    }

    private function retryAttribution(\App\Repository\AttributionRecord $attribution, string $message, bool $rateLimited = false): StepResult
    {
        $attempts = $attribution->attempts + 1;
        if ($attempts >= $this->config->int('net.max_attempts')) {
            $this->attributions->finish($attribution->id, 'failed', $message);

            return StepResult::CONTINUE;
        }
        $delay = $this->backoff->delaySeconds($attempts);
        $this->attributions->retryLater($attribution->id, $attempts, Time::iso($this->clock->now()->modify('+' . $delay . ' seconds')), $message);

        return $rateLimited ? StepResult::YIELD : StepResult::CONTINUE;
    }

    private function beginChangesets(RunRecord $run, int $attributionId, Budget $budget): StepResult
    {
        $candidates = $this->attributions->candidates($attributionId);
        $ids = [];
        foreach ($candidates as $candidate) {
            if ($candidate->changesetId !== null && !in_array($candidate->changesetId, $ids, true)) {
                $ids[] = $candidate->changesetId;
            }
            if (count($ids) >= $this->config->int('attribution.max_changesets')) {
                break;
            }
        }
        if ($ids === [] || !$this->config->bool('osm_api.enabled')) {
            $this->attributions->finish($attributionId, 'done');

            return StepResult::CONTINUE;
        }
        $state = ['attribution_id' => $attributionId, 'ids' => $ids, 'index' => 0];
        $summary = $run->summary;
        $summary[self::CHANGESET_STATE] = $state;
        $this->runs->setSummary($run->id, $summary);

        return $this->fetchNextChangeset($run, $attributionId, $state, $budget);
    }

    /**
     * @param array{attribution_id:int,ids:list<int>,index:int} $state
     */
    private function fetchNextChangeset(RunRecord $run, int $attributionId, array $state, Budget $budget): StepResult
    {
        $ids = array_values(array_map('intval', $state['ids'] ?? []));
        $index = (int) ($state['index'] ?? 0);
        while ($index < count($ids)) {
            $id = $ids[$index];
            if (!$budget->allowsRequest()) {
                return StepResult::STOP;
            }
            try {
                $this->osmApi->changeset($id);
            } catch (BudgetExceeded) {
                return StepResult::STOP;
            } catch (LimitReached | CircuitOpen $e) {
                $until = $e instanceof LimitReached ? $e->retryAt : $e->until;
                $this->attributions->defer($attributionId, Time::iso($until));
                $summary = $run->summary;
                $state['index'] = $index;
                $summary[self::CHANGESET_STATE] = $state;
                $this->runs->setSummary($run->id, $summary);

                return StepResult::YIELD;
            } catch (NetworkException $e) {
                $this->logger->warning('changeset fetch failed', ['id' => $id, 'error' => $e->getMessage()]);
                $index++;
                continue;
            }
            $index++;
            $summary = $run->summary;
            $state['index'] = $index;
            $summary[self::CHANGESET_STATE] = $state;
            $this->runs->setSummary($run->id, $summary);

            return StepResult::CONTINUE;
        }
        $this->attributions->finish($attributionId, 'done');
        $this->clearChangesetState($run);

        return StepResult::CONTINUE;
    }

    private function clearChangesetState(RunRecord $run): void
    {
        $summary = $run->summary;
        unset($summary[self::CHANGESET_STATE]);
        $this->runs->setSummary($run->id, $summary);
    }

    private function setLikelyCauses(RunRecord $run): void
    {
        $engineChanged = $run->flag('engine_changed');
        foreach ($this->deviations->forRun($run->id) as $deviation) {
            if ($deviation->findingId === null) {
                continue;
            }
            $attribution = $this->attributions->forDeviation($deviation->id);
            $cause = 'no_osm_change_found';
            if ($attribution === null) {
                $cause = $engineChanged ? 'engine_or_profile_change' : 'no_osm_change_found';
            } elseif (in_array($attribution->status, ['failed', 'skipped_limit', 'skipped_disabled'], true)) {
                $cause = 'unknown';
            } elseif ($attribution->status === 'done') {
                foreach ($this->attributions->candidates($attribution->id) as $candidate) {
                    if ($candidate->score >= 0.5) {
                        $cause = 'osm_change';
                        break;
                    }
                }
                if ($cause === 'no_osm_change_found' && $engineChanged) {
                    $cause = 'engine_or_profile_change';
                }
            }
            $this->findings->setLikelyCause($deviation->findingId, $cause);
        }
    }
}
