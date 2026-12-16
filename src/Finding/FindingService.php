<?php

declare(strict_types=1);

namespace App\Finding;

use App\Compare\Deviation;
use App\Db\Database;
use App\Job\Scheduler;
use App\Repository\DeviationRecord;
use App\Repository\DeviationRepository;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\RunRecord;
use App\Support\Clock;
use App\Support\Time;
use App\Support\ValidationException;
use DateTimeImmutable;

/**
 * Findings across runs (SPECIFICATION section 7): matching, the system transitions of the state machine and the
 * user actions.
 */
final class FindingService
{
    /** Margin around a finding that must have been routed completely before it may be resolved (section 7.4). */
    public const COVERAGE_MARGIN_M = 100.0;

    private readonly FindingMatcher $matcher;
    private readonly ChangeDetector $changes;

    public function __construct(
        private readonly Database $db,
        private readonly FindingRepository $findings,
        private readonly DeviationRepository $deviations,
        private readonly Scheduler $scheduler,
        private readonly Clock $clock,
        private readonly FindingConfig $config,
    ) {
        $this->matcher = new FindingMatcher($config);
        $this->changes = new ChangeDetector($config);
    }

    /**
     * Applies the deviations of a compared run to the findings. Must run in the same transaction that stores the
     * deviations (the caller guards it against a second call for the same run).
     *
     * @param list<array{id:int,deviation:Deviation}> $deviations stored deviations of the run
     * @param list<array{0:float,1:float,2:bool}> $coverage reference intervals of the chunks and whether they are done
     * @return list<int> ids of the deviations that belong to new, significantly changed or reopened findings
     */
    public function ingestRun(RunRecord $run, int $referenceId, array $deviations, array $coverage, bool $engineChanged, bool $partial): array
    {
        $now = $this->clock->now();
        $nowIso = Time::iso($now);
        $candidates = $this->findings->matchCandidates(
            $run->routeId,
            $referenceId,
            Time::iso($now->modify('-' . $this->config->reopenWindowDays . ' days')),
        );
        $taken = [];
        $attribute = [];

        foreach ($deviations as ['id' => $deviationId, 'deviation' => $deviation]) {
            $record = $this->deviations->find($deviationId);
            if ($record === null) {
                continue;
            }
            $data = [
                'kind' => $deviation->kind,
                'severity' => $deviation->severity,
                'deviation_id' => $deviationId,
                'engine_changed' => $engineChanged,
                'partial' => $partial,
            ];
            $finding = $this->matcher->match($deviation->kind, $deviation->refFromM, $deviation->refToM, $candidates, $taken);

            if ($finding === null) {
                $findingId = $this->findings->insert(
                    $run->routeId,
                    $referenceId,
                    $deviation->kind,
                    $deviation->severity,
                    $deviation->title,
                    $deviation->refFromM,
                    $deviation->refToM,
                    $run->id,
                    $deviationId,
                    $deviation->fingerprint(),
                    $nowIso,
                );
                $this->deviations->setFinding($deviationId, $findingId);
                $this->findings->addEvent($findingId, $nowIso, 'detected', null, 'open', 'system', $run->id, '', $data);
                $attribute[] = $deviationId;
                continue;
            }

            $taken[$finding->id] = true;
            $base = $this->baseDeviation($finding);
            $this->deviations->setFinding($deviationId, $finding->id);
            $significant = $base !== null && $this->changes->isSignificant($record, $base);
            if ($this->applyObservation($finding, $deviation, $deviationId, $significant, $run, $now, $data)) {
                $attribute[] = $deviationId;
            }
        }

        foreach ($candidates as $finding) {
            if (isset($taken[$finding->id]) || !in_array($finding->state, ['open', 'accepted', 'ignored', 'osm_error'], true)) {
                continue;
            }
            if (self::fullyChecked($finding->refFromM, $finding->refToM, $coverage)) {
                $this->findings->resolve($finding->id, $run->id, $nowIso);
                $this->findings->addEvent($finding->id, $nowIso, 'resolved', $finding->state, 'resolved', 'system', $run->id, '', [
                    'kind' => $finding->kind,
                    'severity' => $finding->severity,
                ]);
            }
        }

        return $attribute;
    }

    /**
     * @param array<string,mixed> $data
     * @return bool true if the observation needs an attribution (new information)
     */
    private function applyObservation(
        FindingRecord $finding,
        Deviation $deviation,
        int $deviationId,
        bool $significant,
        RunRecord $run,
        DateTimeImmutable $now,
        array $data,
    ): bool {
        $nowIso = Time::iso($now);
        $observe = fn () => $this->findings->observe(
            $finding->id,
            $deviation->kind,
            $deviation->severity,
            $deviation->title,
            $deviation->refFromM,
            $deviation->refToM,
            $run->id,
            $deviationId,
            $deviation->fingerprint(),
            $nowIso,
        );
        $seen = function () use ($finding, $run, $deviationId, $nowIso, $data): void {
            $this->findings->touchSeen($finding->id, $run->id, $deviationId, $nowIso);
            if (!$this->findings->hasEvent($finding->id, $run->id, 'seen')) {
                $this->findings->addEvent($finding->id, $nowIso, 'seen', $finding->state, $finding->state, 'system', $run->id, '', $data);
            }
        };

        switch ($finding->state) {
            case 'resolved':
                $observe();
                $this->findings->setState($finding->id, 'open', $nowIso);
                $this->findings->addEvent($finding->id, $nowIso, 'reopened', 'resolved', 'open', 'system', $run->id, '', $data);

                return true;

            case 'open':
            case 'osm_error':
                if ($significant) {
                    $observe();
                    $this->findings->addEvent($finding->id, $nowIso, 'changed', $finding->state, $finding->state, 'system', $run->id, '', $data);

                    return true;
                }
                $seen();

                return false;

            case 'accepted':
            case 'ignored':
                if ($significant) {
                    $observe();
                    $this->findings->setState($finding->id, 'open', $nowIso);
                    $this->findings->addEvent($finding->id, $nowIso, 'changed', $finding->state, 'open', 'system', $run->id, '', $data);

                    return true;
                }
                if ($finding->state === 'ignored' && $finding->ignoreUntil !== null && Time::parse($finding->ignoreUntil) < $now) {
                    $this->findings->touchSeen($finding->id, $run->id, $deviationId, $nowIso);
                    $this->findings->setState($finding->id, 'open', $nowIso);
                    $this->findings->addEvent($finding->id, $nowIso, 'state_changed', 'ignored', 'open', 'system', $run->id, 'Ignorieren abgelaufen', $data);

                    return false;
                }
                $seen();

                return false;
        }

        return false;
    }

    /** The deviation the finding was last notified with, else its first one (section 7.2). */
    private function baseDeviation(FindingRecord $finding): ?DeviationRecord
    {
        if ($finding->notifiedDeviationId !== null) {
            $notified = $this->deviations->find($finding->notifiedDeviationId);
            if ($notified !== null) {
                return $notified;
            }
        }

        return $this->deviations->firstForFinding($finding->id);
    }

    /**
     * Section 7.4: every chunk overlapping the interval ± 100 m is done.
     *
     * @param list<array{0:float,1:float,2:bool}> $coverage
     */
    public static function fullyChecked(float $from, float $to, array $coverage): bool
    {
        $a = $from - self::COVERAGE_MARGIN_M;
        $b = $to + self::COVERAGE_MARGIN_M;
        $overlapping = 0;
        foreach ($coverage as [$chunkFrom, $chunkTo, $done]) {
            if ($chunkFrom <= $b && $chunkTo >= $a) {
                $overlapping++;
                if (!$done) {
                    return false;
                }
            }
        }

        return $overlapping > 0;
    }

    /**
     * New reference confirmed: all findings of the route that are not resolved become superseded (section 5.5).
     */
    public function supersedeForReference(int $routeId, int $newReferenceId): int
    {
        $nowIso = Time::iso($this->clock->now());
        $count = 0;
        foreach ($this->findings->supersedable($routeId, $newReferenceId) as $finding) {
            $this->findings->setState($finding->id, 'superseded', $nowIso);
            $this->findings->addEvent($finding->id, $nowIso, 'state_changed', $finding->state, 'superseded', 'user', null, 'Neue Referenz bestätigt');
            $count++;
        }

        return $count;
    }

    /**
     * User action of section 7.3 (accept, ignore, mark_osm_error, reopen, recheck, note).
     *
     * @throws InvalidTransition
     * @throws ValidationException if a recheck is rejected by the limits
     */
    public function transition(int $findingId, string $action, string $note = '', ?DateTimeImmutable $ignoreUntil = null): FindingRecord
    {
        $note = trim(mb_substr($note, 0, 2000));

        return $this->db->transaction(function () use ($findingId, $action, $note, $ignoreUntil): FindingRecord {
            $finding = $this->findings->find($findingId);
            if ($finding === null) {
                throw new InvalidTransition('Die Meldung existiert nicht.');
            }
            $target = FindingStateMachine::target($finding->state, $action);
            $nowIso = Time::iso($this->clock->now());

            if ($action === 'recheck') {
                $result = $this->scheduler->enqueueManual($finding->routeId, false, 'recheck');
                if (!$result->ok()) {
                    throw new ValidationException($result->message);
                }
                $this->findings->addEvent($finding->id, $nowIso, 'recheck_requested', $finding->state, $finding->state, 'user', $result->runId, $note);
            } elseif ($action === 'note') {
                if ($note === '') {
                    throw new ValidationException('Bitte eine Notiz eingeben.');
                }
                $this->findings->addEvent($finding->id, $nowIso, 'note', null, null, 'user', null, $note);
            } else {
                if ($ignoreUntil !== null && $ignoreUntil <= $this->clock->now()) {
                    throw new ValidationException('Das Ablaufdatum muss in der Zukunft liegen.');
                }
                $this->findings->setState($finding->id, $target, $nowIso, $action === 'ignore' && $ignoreUntil !== null ? Time::iso($ignoreUntil) : null);
                $this->findings->addEvent($finding->id, $nowIso, 'state_changed', $finding->state, $target, 'user', null, $note);
            }

            $updated = $this->findings->find($finding->id);
            if ($updated === null) {
                throw new \LogicException('Finding vanished.');
            }

            return $updated;
        });
    }
}
