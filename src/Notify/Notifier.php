<?php

declare(strict_types=1);

namespace App\Notify;

use App\App\Config;
use App\Compare\DeviationClassifier;
use App\Repository\AttributionRepository;
use App\Repository\ChangesetRepository;
use App\Repository\DeviationRepository;
use App\Repository\FindingEventRecord;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\NotificationRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Format;
use App\Support\Logger;
use App\Support\Time;
use DateTimeZone;
use Throwable;

/**
 * Mail outbox (SPECIFICATION section 12.1): one summary mail per run, technical alerts at most once per type and 24 h.
 */
final class Notifier
{
    public const ALERT_LABELS = [
        'circuit_open' => 'Dienst vorübergehend gesperrt (Circuit offen)',
        'blocked_403' => 'Möglicherweise gesperrt (HTTP 403)',
        'technical_failures' => 'Wiederholte technische Fehlschläge',
        'backup_integrity' => 'Backup fehlerhaft',
        'limit_reached' => 'Tageslimit erreicht',
    ];

    private const KIND_LABELS = ['new' => 'NEU', 'changed' => 'GEÄNDERT', 'resolved' => 'BEHOBEN'];

    public function __construct(
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly NotificationRepository $notifications,
        private readonly FindingRepository $findings,
        private readonly DeviationRepository $deviations,
        private readonly AttributionRepository $attributions,
        private readonly ChangesetRepository $changesets,
        private readonly RouteRepository $routes,
        private readonly RunRepository $runs,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Queues the summary mail of a finished run if it has mail-worthy events. Idempotent.
     *
     * @return int|null id of the queued notification
     */
    public function queueForRun(int $runId): ?int
    {
        $run = $this->runs->find($runId);
        if ($run === null || $run->isSetup() || $this->notifications->existsForRun($runId)) {
            return null;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null) {
            return null;
        }

        $items = [];
        foreach ($this->findings->eventsForRun($runId) as $event) {
            $finding = $this->findings->find($event->findingId);
            if ($finding === null) {
                continue;
            }
            $category = self::category($event);
            if ($category !== null && $this->isMailWorthy($event, $finding)) {
                $items[$finding->id] = ['category' => $category, 'event' => $event, 'finding' => $finding];
            }
        }
        if ($items === []) {
            return null;
        }

        $counts = ['new' => 0, 'changed' => 0, 'resolved' => 0];
        $notified = [];
        $blocks = [];
        foreach ($items as $findingId => $item) {
            $counts[$item['category']]++;
            $deviationId = self::deviationId($item['event']);
            if ($item['category'] !== 'resolved' && $deviationId !== null) {
                $notified[(string) $findingId] = $deviationId;
            }
            $blocks[] = $this->findingBlock(count($blocks) + 1, $item['category'], $item['finding'], $deviationId);
        }

        $subject = sprintf(
            '[OSM Route Monitor] %s: %d neue, %d geänderte, %d behobene Abweichungen',
            self::oneLine($route->name),
            $counts['new'],
            $counts['changed'],
            $counts['resolved'],
        );
        $format = new Format($this->config->string('app.timezone_display'));
        $lines = [
            'Route: ' . self::oneLine($route->name),
            'Prüfung vom ' . $format->dateTime($run->finishedAt ?? Time::iso($this->clock->now())),
            'Lauf: ' . $this->url('/runs/' . $run->id),
        ];
        if ($run->flag('engine_changed')) {
            $lines[] = 'Hinweis: Engine/Profil geändert – Abweichungen können ohne OSM-Änderung entstanden sein.';
        }
        if ($run->flag('partial')) {
            $lines[] = 'Hinweis: Teilprüfung – nicht alle Abschnitte konnten geroutet werden.';
        }
        $body = implode("\n", $lines) . "\n\n" . implode("\n\n", $blocks) . "\n\n-- \nOSM Route Monitor (automatisch erzeugt)\n";

        return $this->notifications->insert($runId, 'run_summary', null, $subject, $body, ['findings' => $notified], Time::iso($this->clock->now()));
    }

    /** @return bool true if a new alert mail was queued (at most one per type and 24 hours) */
    public function queueTechnicalAlert(string $type, string $text): bool
    {
        $now = $this->clock->now();
        if ($this->notifications->alertSince($type, Time::iso($now->modify('-24 hours')))) {
            return false;
        }
        $label = self::ALERT_LABELS[$type] ?? $type;
        $body = $text . "\n\nZeitpunkt: " . (new Format($this->config->string('app.timezone_display')))->dateTime(Time::iso($now))
            . "\nÜbersicht: " . $this->url('/')
            . "\n\nDiese Mail wird je Hinweisart höchstens einmal in 24 Stunden versendet.\n\n-- \nOSM Route Monitor (automatisch erzeugt)\n";
        $this->notifications->insert(null, 'technical_alert', $type, '[OSM Route Monitor] Technischer Hinweis: ' . $label, $body, [], Time::iso($now));
        $this->logger->warning('technical alert queued', ['type' => $type]);

        return true;
    }

    /** Sends up to $max queued mails (pending, or failed with attempts left). @return int mails sent */
    public function flush(int $max = 5): int
    {
        $now = $this->clock->now();
        $today = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $sentToday = $this->notifications->sentOn($today);
        $limit = $this->config->int('limits.mail_per_day');
        $enabled = $this->config->bool('mail.enabled');
        $sent = 0;

        foreach ($this->notifications->sendable($max) as $mail) {
            if (!$enabled) {
                $this->notifications->markSuppressed($mail->id);
                continue;
            }
            if ($sentToday >= $limit) {
                $this->notifications->markSuppressed($mail->id);
                $this->logger->warning('mail suppressed: daily limit reached', ['notification' => $mail->id]);
                continue;
            }
            $attempts = $mail->attempts + 1;
            try {
                $ok = $this->mailer->send(
                    self::oneLine($this->config->string('mail.to')),
                    mb_encode_mimeheader(self::oneLine($mail->subject), 'UTF-8', 'B', "\r\n"),
                    $mail->body,
                    $this->headers(),
                );
            } catch (Throwable $e) {
                $this->logger->exception('mail failed', $e, ['notification' => $mail->id]);
                $ok = false;
            }
            if (!$ok) {
                $this->notifications->markFailed($mail->id, $attempts, 'mail() lieferte false');
                continue;
            }
            $nowIso = Time::iso($this->clock->now());
            $this->notifications->markSent($mail->id, $attempts, $nowIso);
            $sentToday++;
            $sent++;
            $findings = $mail->data['findings'] ?? [];
            foreach (is_array($findings) ? $findings : [] as $findingId => $deviationId) {
                if (is_numeric($findingId) && is_int($deviationId)) {
                    $this->findings->setNotifiedDeviation((int) $findingId, $deviationId);
                    $this->findings->addEvent((int) $findingId, $nowIso, 'notified', null, null, 'system', $mail->runId);
                }
            }
        }

        return $sent;
    }

    /** Mails suppressed by the daily limit in the last 7 days (dashboard hint, T-NOTIFY-04). */
    public function recentlySuppressed(): int
    {
        return $this->notifications->suppressedSince(Time::iso($this->clock->now()->modify('-7 days')));
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return [
            'From' => self::oneLine($this->config->string('mail.from')),
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
            'Auto-Submitted' => 'auto-generated',
        ];
    }

    /** new / changed / resolved, or null if the event never produces mail. */
    private static function category(FindingEventRecord $event): ?string
    {
        return match ($event->type) {
            'detected', 'reopened' => 'new',
            'changed' => 'changed',
            'state_changed' => $event->actor === 'system' && $event->toState === 'open' ? 'changed' : null,
            'resolved' => in_array($event->fromState, ['open', 'osm_error'], true) ? 'resolved' : null,
            default => null,
        };
    }

    private function isMailWorthy(FindingEventRecord $event, FindingRecord $finding): bool
    {
        $kind = is_string($event->data['kind'] ?? null) ? $event->data['kind'] : $finding->kind;
        $severity = is_string($event->data['severity'] ?? null) ? $event->data['severity'] : $finding->severity;
        if ($event->type === 'resolved' && !$this->config->bool('mail.notify_resolved')) {
            return false;
        }
        if ($kind === 'geometry_shift' && !$this->config->bool('mail.notify_geometry_shift')) {
            return false;
        }

        return $severity === 'major' || $this->config->bool('mail.notify_minor');
    }

    private static function deviationId(FindingEventRecord $event): ?int
    {
        $id = $event->data['deviation_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    private function findingBlock(int $number, string $category, FindingRecord $finding, ?int $deviationId): string
    {
        $lines = [sprintf('%d) [%s] %s', $number, self::KIND_LABELS[$category], self::oneLine($finding->title))];
        $lines[] = '   Bereich: ' . DeviationClassifier::kmRange($finding->refFromM, $finding->refToM);
        $deviation = $deviationId === null ? null : $this->deviations->find($deviationId);
        if ($deviation !== null && $category !== 'resolved') {
            if ($deviation->kind !== 'routing_failure') {
                $lines[] = '   Δ Länge: ' . DeviationClassifier::signedLength($deviation->deltaLengthM);
            }
            $lines[] = '   Wege vorher: ' . ($deviation->refWaytags === [] ? '–' : implode(' | ', $deviation->refWaytags));
            $lines[] = '   Wege jetzt: ' . ($deviation->curWaytags === [] ? '–' : implode(' | ', $deviation->curWaytags));
            $causes = $this->causes($deviation->id);
            if ($causes !== []) {
                $lines[] = '   Mögliche Ursachen:';
                foreach ($causes as $cause) {
                    $lines[] = '   - ' . $cause;
                }
            }
        }
        $lines[] = '   Meldung: ' . $this->url('/findings/' . $finding->id);

        return implode("\n", $lines);
    }

    /** @return list<string> top 3 candidate changesets as text */
    private function causes(int $deviationId): array
    {
        $attribution = $this->attributions->forDeviation($deviationId);
        if ($attribution === null || $attribution->status !== 'done') {
            return [];
        }
        $out = [];
        $seen = [];
        $candidates = $this->attributions->candidates($attribution->id);
        $changesets = $this->changesets->findMany(array_values(array_filter(array_map(
            static fn ($c): ?int => $c->changesetId,
            $candidates,
        ), static fn (?int $id): bool => $id !== null)));
        foreach ($candidates as $candidate) {
            if ($candidate->score <= 0.0) {
                continue;
            }
            $key = $candidate->changesetId ?? -$candidate->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $text = sprintf('%s %d (%s)', ucfirst($candidate->osmType), $candidate->osmId, $candidate->reasons[0] ?? $candidate->action);
            if ($candidate->changesetId !== null) {
                $changeset = $changesets[$candidate->changesetId] ?? null;
                $text .= sprintf(', Changeset %d', $candidate->changesetId);
                $user = $changeset?->user ?? $candidate->osmUser;
                if ($user !== null && $user !== '') {
                    $text .= ' von ' . self::oneLine($user);
                }
                if ($changeset !== null && $changeset->comment !== null && $changeset->comment !== '') {
                    $text .= ': „' . self::shorten(self::oneLine($changeset->comment), 120) . '“';
                }
            }
            $out[] = $text;
            if (count($out) === 3) {
                break;
            }
        }

        return $out;
    }

    private function url(string $path): string
    {
        return rtrim($this->config->string('app.base_url'), '/') . $path;
    }

    public static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\t\x00]+/', ' ', $value));
    }

    private static function shorten(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
    }
}
