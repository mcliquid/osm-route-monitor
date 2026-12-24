<?php

declare(strict_types=1);

namespace App\Finding;

use App\App\Config;
use App\Compare\Deviation;
use App\Db\Database;
use App\Job\Scheduler;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\RunRecord;
use App\Support\Clock;
use App\Support\Time;
use App\Support\ValidationException;
use DateTimeImmutable;

final class FindingService
{
    public const COVERAGE_MARGIN_M = 100.0;

    private readonly FindingMatcher $matcher;
    private readonly ChangeDetector $changes;

    public function __construct(
        private readonly Database $db,
        private readonly FindingRepository $findings,
        private readonly Scheduler $scheduler,
        private readonly Clock $clock,
        private readonly FindingConfig $config,
        private readonly Config $appConfig,
    ) {
        $this->matcher = new FindingMatcher($config);
        $this->changes = new ChangeDetector($config);
    }

    /**
     * @param list<Deviation> $deviations
     * @param list<array{0:float,1:float,2:bool}> $coverage
     * @return list<int> finding ids that need mail attribution for this run
     */
    public function ingestRun(RunRecord $run, int $referenceId, array $deviations, array $coverage, bool $engineChanged, bool $partial): array
    {
        unset($engineChanged, $partial);
        $now = $this->clock->now();
        $nowIso = Time::iso($now);
        $candidates = $this->findings->matchCandidates(
            $run->routeId,
            $referenceId,
            Time::iso($now->modify('-' . $this->config->reopenWindowDays . ' days')),
        );
        $taken = [];
        $attribute = [];

        foreach ($deviations as $deviation) {
            $finding = $this->matcher->match($deviation->kind, $deviation->refFromM, $deviation->refToM, $candidates, $taken);

            if ($finding === null) {
                $mail = $this->isMailWorthy($deviation, 'new');
                $findingId = $this->findings->insert($run->routeId, $referenceId, $deviation, $run->id, $nowIso, $mail);
                if ($mail) {
                    $attribute[] = $findingId;
                }
                continue;
            }

            $taken[$finding->id] = true;
            $fresh = $this->findings->find($finding->id);
            if ($fresh === null) {
                continue;
            }
            $base = $this->baseSnapshot($fresh);
            $significant = $this->changes->isSignificant($deviation, $base);
            if ($this->applyObservation($fresh, $deviation, $significant, $run, $nowIso, $attribute)) {
                $attribute[] = $finding->id;
            }
        }

        foreach ($candidates as $finding) {
            if (isset($taken[$finding->id]) || !in_array($finding->state, ['open', 'ignored'], true)) {
                continue;
            }
            if (self::fullyChecked($finding->refFromM, $finding->refToM, $coverage)) {
                $mail = $this->appConfig->bool('mail.notify_resolved')
                    && in_array($finding->state, ['open'], true);
                $this->findings->resolve($finding->id, $run->id, $nowIso, $mail);
                if ($mail) {
                    $attribute[] = $finding->id;
                }
            }
        }

        return $attribute;
    }

    /**
     * @param list<int> $attribute
     */
    private function applyObservation(
        FindingRecord $finding,
        Deviation $deviation,
        bool $significant,
        RunRecord $run,
        string $nowIso,
        array &$attribute,
    ): bool {
        $observe = function (bool $mail) use ($finding, $deviation, $run, $nowIso): void {
            $this->findings->observe($finding, $deviation, $run->id, $nowIso, $mail);
        };

        switch ($finding->state) {
            case 'resolved':
                $observe($this->isMailWorthy($deviation, 'new'));
                $this->findings->setState($finding->id, 'open', $nowIso);

                return true;

            case 'open':
                if ($significant) {
                    $observe($this->isMailWorthy($deviation, 'changed'));

                    return true;
                }
                $this->findings->touchSeen($finding->id, $run->id, $nowIso);

                return false;

            case 'ignored':
                if ($significant) {
                    $observe($this->isMailWorthy($deviation, 'changed'));
                    $this->findings->setState($finding->id, 'open', $nowIso);

                    return true;
                }
                $this->findings->touchSeen($finding->id, $run->id, $nowIso);

                return false;
        }

        return false;
    }

    private function baseSnapshot(FindingRecord $finding): FindingRecord
    {
        return $finding;
    }

    private function isMailWorthy(Deviation $deviation, string $category): bool
    {
        unset($category);
        if ($deviation->kind === 'geometry_shift' && !$this->appConfig->bool('mail.notify_geometry_shift')) {
            return false;
        }

        return $deviation->severity === 'major' || $this->appConfig->bool('mail.notify_minor');
    }

    /**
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

    /** Resolve open findings on other references when a new reference is confirmed. */
    public function supersedeForReference(int $routeId, int $newReferenceId): int
    {
        $nowIso = Time::iso($this->clock->now());
        $count = 0;
        foreach ($this->findings->supersedable($routeId, $newReferenceId) as $finding) {
            $this->findings->resolve($finding->id, null, $nowIso, false);
            $count++;
        }

        return $count;
    }

    public function transition(int $findingId, string $action, string $note = '', ?DateTimeImmutable $ignoreUntil = null): FindingRecord
    {
        unset($ignoreUntil);
        $note = trim(mb_substr($note, 0, 2000));

        return $this->db->transaction(function () use ($findingId, $action, $note): FindingRecord {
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
            } elseif ($action === 'note') {
                if ($note === '') {
                    throw new ValidationException('Bitte eine Notiz eingeben.');
                }
                $this->findings->setNote($finding->id, $note, $nowIso);
            } else {
                $this->findings->setState($finding->id, $target, $nowIso);
                if ($note !== '') {
                    $this->findings->setNote($finding->id, $note, $nowIso);
                }
            }

            $updated = $this->findings->find($finding->id);
            if ($updated === null) {
                throw new \LogicException('Finding vanished.');
            }

            return $updated;
        });
    }
}