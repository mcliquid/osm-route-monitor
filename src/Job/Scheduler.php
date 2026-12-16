<?php

declare(strict_types=1);

namespace App\Job;

use App\App\Config;
use App\Db\Database;
use App\Net\NetPolicy;
use App\Net\UsageLimiter;
use App\Notify\Notifier;
use App\Repository\ManualCheckRepository;
use App\Repository\ProviderStateRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\RunAlreadyActive;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Format;
use App\Support\Logger;
use App\Support\Random;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Scheduling of check runs (SPECIFICATION section 8.1, 8.2).
 */
final class Scheduler
{
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly Random $random,
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly RunRepository $runs,
        private readonly ManualCheckRepository $manualChecks,
        private readonly ProviderStateRepository $providerStates,
        private readonly UsageLimiter $usage,
        private readonly Notifier $notifier,
        private readonly Logger $logger,
    ) {
    }

    /** Queues at most one due scheduled run, only inside cron.scheduled_window. @return int runs queued (0 or 1) */
    public function enqueueDue(): int
    {
        $now = $this->clock->now();
        if (!$this->inWindow($now)) {
            return 0;
        }
        foreach ($this->routes->due(Time::iso($now)) as $route) {
            $reference = $this->references->current($route->id);
            if ($reference === null) {
                continue;
            }
            try {
                $runId = $this->runs->insert($route->id, $reference->id, $reference->waypointSetId, 'scheduled', Time::iso($now));
                $this->logger->info('scheduled run queued', ['route' => $route->id, 'run' => $runId]);

                return 1;
            } catch (RunAlreadyActive) {
                continue;
            }
        }

        return 0;
    }

    /** Manual check ("Jetzt prüfen", trigger manual) or "Erneut prüfen" of a finding (trigger recheck). */
    public function enqueueManual(int $routeId, bool $force, string $trigger = 'manual'): EnqueueResult
    {
        return $this->db->transaction(function () use ($routeId, $force, $trigger): EnqueueResult {
            $now = $this->clock->now();
            $nowIso = Time::iso($now);
            $route = $this->routes->find($routeId);
            if ($route === null || $route->isDeleted() || $route->status !== 'active') {
                return EnqueueResult::rejected('Die Route ist nicht aktiv; nur aktive Routen können geprüft werden.');
            }
            $reference = $this->references->current($routeId);
            if ($reference === null) {
                return EnqueueResult::rejected('Die Route hat keine bestätigte Referenz.');
            }
            if ($this->runs->activeForRoute($routeId) !== null) {
                return EnqueueResult::rejected('Prüfung läuft bereits.');
            }
            $gap = $this->config->int('manual.min_gap_minutes');
            $last = $this->manualChecks->lastForRoute($routeId);
            if ($last !== null && Time::parse($last) > $now->modify('-' . $gap . ' minutes')) {
                return EnqueueResult::rejected(sprintf('Die letzte manuelle Prüfung dieser Route liegt weniger als %d Minuten zurück.', $gap));
            }
            $dayStart = Time::iso($now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0));
            $perRoute = $this->config->int('manual.per_route_per_day');
            if ($this->manualChecks->countForRouteSince($routeId, $dayStart) >= $perRoute) {
                return EnqueueResult::rejected(sprintf('Tageslimit erreicht: höchstens %d manuelle Prüfungen pro Route und Tag.', $perRoute));
            }
            $global = $this->config->int('manual.global_per_day');
            if ($this->manualChecks->countSince($dayStart) >= $global) {
                return EnqueueResult::rejected(sprintf('Tageslimit erreicht: höchstens %d manuelle Prüfungen pro Tag.', $global));
            }
            $circuit = $this->providerStates->get(NetPolicy::BROUTER)->circuitOpenUntil;
            if ($circuit !== null && $circuit > $now) {
                return EnqueueResult::rejected('Der Routing-Dienst ist vorübergehend gesperrt (Circuit offen bis '
                    . (new Format($this->config->string('app.timezone_display')))->dateTime(Time::iso($circuit)) . ').');
            }
            if ($this->usage->used(NetPolicy::BROUTER) >= $this->usage->limit(NetPolicy::BROUTER)) {
                return EnqueueResult::rejected('Das Tageslimit für Routing-Anfragen ist erreicht.');
            }

            try {
                $runId = $this->runs->insert($routeId, $reference->id, $reference->waypointSetId, $trigger, $nowIso, ['force' => $force]);
            } catch (RunAlreadyActive) {
                return EnqueueResult::rejected('Prüfung läuft bereits.');
            }
            $this->manualChecks->add($routeId, $nowIso);
            $this->logger->info('manual run queued', ['route' => $routeId, 'run' => $runId, 'trigger' => $trigger]);

            return EnqueueResult::queued($runId);
        });
    }

    /**
     * Next date after a finished check run (section 8.1). Not used for setup runs.
     */
    public function afterRun(RunRecord $run): void
    {
        if ($run->isSetup()) {
            return;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null || $route->isDeleted() || $route->status !== 'active') {
            return;
        }
        $now = $this->clock->now();
        $finished = $run->finishedAt !== null ? Time::parse($run->finishedAt) : $now;
        $interval = '+' . $route->checkIntervalDays . ' days';
        $retryHours = array_values(array_map('intval', $this->config->array('schedule.technical_retry_hours')));

        if ($run->status === 'failed_technical') {
            $failures = $this->runs->trailingTechnicalFailures($route->id);
            if ($failures >= 1 && $failures <= count($retryHours)) {
                $next = $now->modify('+' . $retryHours[$failures - 1] . ' hours');
            } else {
                $next = $now->modify($interval);
                $this->notifier->queueTechnicalAlert('technical_failures', sprintf(
                    'Die Route „%s“ konnte %d-mal in Folge nicht geprüft werden (technische Fehler). Die nächste Prüfung folgt im normalen Intervall. Bitte Provider-Status und Log prüfen.',
                    Notifier::oneLine($route->name),
                    $failures,
                ));
            }
            $this->routes->setSchedule($route->id, null, Time::iso($next), $run->id);

            return;
        }

        if ($run->status === 'completed' && $run->flag('partial') && $retryHours !== []) {
            $this->routes->setSchedule($route->id, Time::iso($finished), Time::iso($now->modify('+' . $retryHours[0] . ' hours')), $run->id);

            return;
        }

        if ($run->status === 'completed' || $run->status === 'skipped_unchanged') {
            $this->routes->setSchedule($route->id, Time::iso($finished), Time::iso($finished->modify($interval)), $run->id);
        }
    }

    /** First date after confirming a reference: now + interval + jitter (0 … jitter_max_minutes). */
    public function firstCheckAfterConfirmation(int $intervalDays): DateTimeImmutable
    {
        $jitter = $this->random->int(0, max(0, $this->config->int('schedule.jitter_max_minutes')));

        return $this->clock->now()->modify('+' . $intervalDays . ' days')->modify('+' . $jitter . ' minutes');
    }

    public function inWindow(DateTimeImmutable $now): bool
    {
        $window = $this->config->string('cron.scheduled_window');
        if (preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', $window, $m) !== 1) {
            return true;
        }
        $local = $now->setTimezone(new DateTimeZone($this->config->string('app.timezone_display')));
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');
        $start = (int) $m[1] * 60 + (int) $m[2];
        $end = (int) $m[3] * 60 + (int) $m[4];

        return $start <= $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end;
    }
}
