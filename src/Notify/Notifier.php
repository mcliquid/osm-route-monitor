<?php

declare(strict_types=1);

namespace App\Notify;

use App\App\Config;
use App\Compare\DeviationClassifier;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\MetaRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Repository\Row;
use App\Support\Clock;
use App\Support\Format;
use App\Support\Logger;
use App\Support\Time;
use DateTimeZone;
use Throwable;

/**
 * Mails driven by findings.mail_pending (Block B).
 */
final class Notifier
{
    private const MAIL_MAX_ATTEMPTS = 5;

    private const MAIL_RETRY_GAP_S = 3600;

    public const ALERT_LABELS = [
        'circuit_open' => 'Dienst vorübergehend gesperrt (Circuit offen)',
        'blocked_403' => 'Möglicherweise gesperrt (HTTP 403)',
        'technical_failures' => 'Wiederholte technische Fehlschläge',
        'backup_integrity' => 'Backup fehlerhaft',
        'limit_reached' => 'Tageslimit erreicht',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly MetaRepository $meta,
        private readonly FindingRepository $findings,
        private readonly RouteRepository $routes,
        private readonly RunRepository $runs,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    /** Idempotent: findings for the run should already carry mail_pending from ingest. */
    public function queueForRun(int $runId): ?int
    {
        $pending = $this->findings->mailPendingForRun($runId);

        return $pending === [] ? null : $runId;
    }

    public function queueTechnicalAlert(string $type, string $text): bool
    {
        $now = $this->clock->now();
        $key = 'alert.' . $type . '.last';
        $last = $this->meta->get($key);
        if ($last !== null && Time::parse($last) > $now->modify('-24 hours')) {
            return false;
        }
        $label = self::ALERT_LABELS[$type] ?? $type;
        $body = $text . "\n\nZeitpunkt: " . (new Format($this->config->string('app.timezone_display')))->dateTime(Time::iso($now))
            . "\nÜbersicht: " . $this->url('/')
            . "\n\nDiese Mail wird je Hinweisart höchstens einmal in 24 Stunden versendet.\n\n-- \nOSM Route Monitor (automatisch erzeugt)\n";
        $subject = '[OSM Route Monitor] Technischer Hinweis: ' . $label;
        $queued = $this->enqueueMail(null, $subject, $body);
        if ($queued) {
            $this->meta->set($key, Time::iso($now));
            $this->logger->warning('technical alert queued', ['type' => $type]);
        }

        return $queued;
    }

    public function flush(int $max = 5): int
    {
        $now = $this->clock->now();
        $today = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $sentToday = (int) ($this->meta->get('mail.sent.' . $today) ?? '0');
        $limit = $this->config->int('limits.mail_per_day');
        $enabled = $this->config->bool('mail.enabled');
        $sent = 0;

        foreach ($this->findings->runIdsWithPendingMail($max) as $runId) {
            if (!$enabled) {
                $this->recordSuppressed($runId);
                continue;
            }
            if ($sentToday >= $limit) {
                $this->recordSuppressed($runId);
                $this->logger->warning('mail suppressed: daily limit reached', ['run' => $runId]);
                continue;
            }
            if ($this->mailDeliveryBlocked($runId)) {
                continue;
            }
            if ($this->sendRunSummary($runId)) {
                $sentToday++;
                $sent++;
                $this->meta->set('mail.sent.' . $today, (string) $sentToday);
            }
        }

        $this->flushTechnicalQueue($max - $sent, $sentToday, $limit, $enabled);

        return $sent;
    }

    public function recentlySuppressed(): int
    {
        $raw = $this->meta->get('mail.suppressed_log');
        if ($raw === null || $raw === '') {
            return 0;
        }
        $cutoff = $this->clock->now()->modify('-7 days');
        $count = 0;
        $decoded = json_decode($raw, true);
        foreach (is_array($decoded) ? $decoded : [] as $at) {
            if (is_string($at) && Time::parse($at) >= $cutoff) {
                $count++;
            }
        }

        return $count;
    }

    private function sendRunSummary(int $runId): bool
    {
        $run = $this->runs->find($runId);
        if ($run === null || $run->isSetup()) {
            return false;
        }
        if (($run->summary['mail_delivery'] ?? '') === 'failed') {
            return false;
        }
        $findings = $this->findings->mailPendingForRun($runId);
        if ($findings === []) {
            return false;
        }
        $retryKey = 'mail.retry.' . $runId;
        $priorAttempts = (int) ($this->meta->get($retryKey . '.attempts') ?? '0');
        $lastAt = $this->meta->get($retryKey . '.last_at');
        if ($priorAttempts > 0 && is_string($lastAt) && $lastAt !== '') {
            $nextTry = Time::parse($lastAt)->modify('+' . self::MAIL_RETRY_GAP_S . ' seconds');
            if ($this->clock->now() < $nextTry) {
                return false;
            }
        }
        if ($priorAttempts >= self::MAIL_MAX_ATTEMPTS) {
            $this->abandonMailForRun($runId, 'Versand nach ' . self::MAIL_MAX_ATTEMPTS . ' Versuchen fehlgeschlagen');

            return false;
        }
        $route = $this->routes->find($run->routeId);
        if ($route === null) {
            return false;
        }

        $new = 0;
        $changed = 0;
        $resolved = 0;
        $blocks = [];
        foreach ($findings as $i => $finding) {
            $category = $this->category($finding);
            if ($category === 'new') {
                $new++;
            } elseif ($category === 'changed') {
                $changed++;
            } else {
                $resolved++;
            }
            $blocks[] = $this->findingBlock($i + 1, $category, $finding);
        }

        $subject = sprintf(
            '[OSM Route Monitor] %s: %d neue, %d geänderte, %d behobene Abweichungen',
            self::oneLine($route->name),
            $new,
            $changed,
            $resolved,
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

        $attempts = $priorAttempts + 1;
        try {
            $ok = $this->mailer->send(
                self::oneLine($this->config->string('mail.to')),
                mb_encode_mimeheader(self::oneLine($subject), 'UTF-8', 'B', "\r\n"),
                $body,
                $this->headers(),
            );
        } catch (Throwable $e) {
            $this->logger->exception('mail failed', $e, ['run' => $runId]);
            $ok = false;
        }
        if (!$ok) {
            $nowIso = Time::iso($this->clock->now());
            $this->meta->set($retryKey . '.attempts', (string) $attempts);
            $this->meta->set($retryKey . '.last_at', $nowIso);
            $this->meta->set($retryKey . '.last_error', 'mail() lieferte false');
            if ($attempts >= self::MAIL_MAX_ATTEMPTS) {
                $this->abandonMailForRun($runId, 'Versand nach ' . self::MAIL_MAX_ATTEMPTS . ' Versuchen fehlgeschlagen');
            }

            return false;
        }

        $nowIso = Time::iso($this->clock->now());
        foreach ($findings as $finding) {
            $this->findings->markMailed($finding->id, $nowIso);
        }
        $this->meta->delete($retryKey . '.attempts');
        $this->meta->delete($retryKey . '.last_error');

        return true;
    }

    private function enqueueMail(?int $runId, string $subject, string $body): bool
    {
        $queue = $this->meta->get('mail.technical_queue');
        $decoded = $queue === null ? [] : json_decode($queue, true);
        $items = is_array($decoded) ? $decoded : [];
        $items[] = ['run_id' => $runId, 'subject' => $subject, 'body' => $body, 'attempts' => 0];
        $this->meta->set('mail.technical_queue', Row::encode($items));

        return true;
    }

    private function flushTechnicalQueue(int $max, int $sentToday, int $limit, bool $enabled): void
    {
        if ($max <= 0) {
            return;
        }
        $raw = $this->meta->get('mail.technical_queue');
        if ($raw === null || $raw === '') {
            return;
        }
        $decoded = json_decode($raw, true);
        $items = is_array($decoded) ? $decoded : [];
        $remaining = [];
        $sent = 0;
        foreach ($items as $item) {
            if (!is_array($item) || $sent >= $max) {
                $remaining[] = $item;
                continue;
            }
            if (!$enabled || $sentToday >= $limit) {
                $remaining[] = $item;
                continue;
            }
            $subject = is_string($item['subject'] ?? null) ? $item['subject'] : '';
            $body = is_string($item['body'] ?? null) ? $item['body'] : '';
            try {
                $ok = $this->mailer->send(
                    self::oneLine($this->config->string('mail.to')),
                    mb_encode_mimeheader(self::oneLine($subject), 'UTF-8', 'B', "\r\n"),
                    $body,
                    $this->headers(),
                );
            } catch (Throwable $e) {
                $this->logger->exception('technical mail failed', $e);
                $ok = false;
            }
            if ($ok) {
                $sent++;
                $sentToday++;
                $this->meta->set('mail.sent.' . $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), (string) $sentToday);
            } else {
                $remaining[] = $item;
            }
        }
        $this->meta->set('mail.technical_queue', Row::encode($remaining));
    }

    private function mailDeliveryBlocked(int $runId): bool
    {
        $run = $this->runs->find($runId);

        return $run !== null && ($run->summary['mail_delivery'] ?? '') === 'failed';
    }

    private function abandonMailForRun(int $runId, string $reason): void
    {
        $this->findings->clearMailPendingForRun($runId);
        $run = $this->runs->find($runId);
        if ($run === null) {
            return;
        }
        $summary = $run->summary;
        $summary['mail_delivery'] = 'failed';
        $summary['mail_delivery_error'] = mb_substr($reason, 0, 500);
        $this->runs->setSummary($runId, $summary);
        $this->meta->delete('mail.retry.' . $runId . '.attempts');
        $this->meta->delete('mail.retry.' . $runId . '.last_at');
        $this->meta->delete('mail.retry.' . $runId . '.last_error');
        $this->logger->error('mail abandoned for run', ['run' => $runId, 'reason' => $reason]);
    }

    private function recordSuppressed(int $runId): void
    {
        unset($runId);
        $log = $this->meta->get('mail.suppressed_log');
        $decoded = $log === null ? [] : json_decode($log, true);
        $items = is_array($decoded) ? $decoded : [];
        $items[] = Time::iso($this->clock->now());
        $this->meta->set('mail.suppressed_log', Row::encode($items));
    }

    private function category(FindingRecord $finding): string
    {
        if ($finding->state === 'resolved') {
            return 'resolved';
        }
        if ($finding->lastReportedAt === null) {
            return 'new';
        }

        return 'changed';
    }

    private function findingBlock(int $number, string $category, FindingRecord $finding): string
    {
        $labels = ['new' => 'NEU', 'changed' => 'GEÄNDERT', 'resolved' => 'BEHOBEN'];
        $lines = [sprintf('%d) [%s] %s', $number, $labels[$category] ?? $category, self::oneLine($finding->title))];
        $lines[] = '   Bereich: ' . DeviationClassifier::kmRange($finding->refFromM, $finding->refToM);
        if ($category !== 'resolved' && $finding->kind !== 'routing_failure') {
            $lines[] = '   Δ Länge: ' . DeviationClassifier::signedLength($finding->deltaLengthM);
        }
        $lines[] = '   Meldung: ' . $this->url('/findings/' . $finding->id);

        return implode("\n", $lines);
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

    private function url(string $path): string
    {
        return rtrim($this->config->string('app.base_url'), '/') . $path;
    }

    public static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\t\x00]+/', ' ', $value));
    }
}