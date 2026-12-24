<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Compare\Deviation;
use App\Geo\BoundingBox;
use App\Geo\Polyline;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;
use PHPUnit\Framework\TestCase;

final class NotifyTest extends TestCase
{
    /** @param list<array{severity?:string,mail?:bool,state?:string,resolved_mail?:bool}> $items */
    private function seedPendingFindings(JobHarness $h, array $items, ?int $routeId = null): int
    {
        $routeId ??= RouteHarness::activeRoute($h, GeoFactory::line(3000.0), 'Mallorca 312');
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, 'check', 'manual', $ref->waypointsJson, Time::iso($h->clock->now()));
        $h->runs->finish($runId, 'completed', Time::iso($h->clock->now()));
        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(200.0));
        $now = Time::iso($h->clock->now());

        foreach ($items as $i => $item) {
            $severity = $item['severity'] ?? 'major';
            $d = new Deviation('detour', 100.0 * $i, 100.0 * $i + 200, 100.0 * $i, 100.0 * $i + 300, 80.0, $part, $part, $box, [], [], severity: $severity, title: 'Abweichung ' . $i);
            $mail = ($item['mail'] ?? true) && $severity === 'major';
            $findingId = $h->findingsRepo->insert($routeId, $ref->id, $d, $runId, $now, $mail);
            if (($item['state'] ?? 'open') === 'resolved') {
                $h->findingsRepo->resolve($findingId, $runId, $now, (bool) ($item['resolved_mail'] ?? false));
            }
        }

        return $runId;
    }

    /** T-NOTIFY-01 */
    public function testOneSummaryMailForMixedEvents(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0), configExtra: [
            'mail' => ['notify_minor' => false, 'notify_resolved' => true],
        ]);
        $runId = $this->seedPendingFindings($h, [
            ['mail' => true, 'severity' => 'major'],
            ['mail' => true, 'severity' => 'major'],
            ['mail' => false, 'severity' => 'minor'],
            ['state' => 'resolved', 'resolved_mail' => true, 'severity' => 'major'],
        ]);

        self::assertNotNull($h->notifier->queueForRun($runId));
        self::assertSame(1, $h->notifier->flush(5));
        self::assertSame(1, $h->mailer->count());
        self::assertStringContainsString('neue', mb_strtolower($h->mailer->sent[0]['subject']));
    }

    /** T-NOTIFY-02 */
    public function testNoMailWithoutWorthyEvents(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $runId = $this->seedPendingFindings($h, [['mail' => false, 'severity' => 'major']]);
        self::assertNull($h->notifier->queueForRun($runId));
        self::assertSame(0, $h->notifier->flush(5));
        self::assertSame(0, $h->mailer->count());
    }

    /** T-NOTIFY-03b: after five attempts and one hour gap, mail delivery is marked failed in the UI. */
    public function testMailAbandonedAfterFiveAttempts(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $runId = $this->seedPendingFindings($h, [['mail' => true, 'severity' => 'major']]);
        $h->notifier->queueForRun($runId);
        $h->mailer->succeed = false;
        $key = 'mail.retry.' . $runId;
        $h->meta->set($key . '.attempts', '4');
        $h->meta->set($key . '.last_at', Time::iso($h->clock->now()->modify('-2 hours')));

        self::assertSame(0, $h->notifier->flush(5));
        $run = $h->runs->find($runId);
        self::assertSame('failed', $run?->summary['mail_delivery'] ?? null);
        self::assertSame(0, (int) $h->db->fetchValue('SELECT mail_pending FROM findings WHERE last_seen_run_id = ?', [$runId]));
    }

    /** T-NOTIFY-03 */
    public function testFailedMailIsRetried(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $runId = $this->seedPendingFindings($h, [['mail' => true, 'severity' => 'major']]);
        $h->notifier->queueForRun($runId);
        $h->mailer->succeed = false;
        self::assertSame(0, $h->notifier->flush(5));
        self::assertSame('1', $h->meta->get('mail.retry.' . $runId . '.attempts'));

        $h->clock->advance('+2 hours');
        $h->mailer->succeed = true;
        self::assertSame(1, $h->notifier->flush(5));
        self::assertSame(0, (int) $h->db->fetchValue('SELECT mail_pending FROM findings WHERE last_seen_run_id = ?', [$runId]));
    }

    /** T-NOTIFY-04 */
    public function testDailyMailLimitSuppresses(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0), configExtra: [
            'limits' => ['mail_per_day' => 1],
        ]);
        $run1 = $this->seedPendingFindings($h, [['mail' => true, 'severity' => 'major']]);
        $h->notifier->queueForRun($run1);
        self::assertSame(1, $h->notifier->flush(5));

        $run2 = $this->seedPendingFindings($h, [['mail' => true, 'severity' => 'major']]);
        $h->notifier->queueForRun($run2);
        self::assertSame(0, $h->notifier->flush(5));
        self::assertSame(1, (int) $h->db->fetchValue('SELECT mail_pending FROM findings WHERE last_seen_run_id = ?', [$run2]));
        self::assertGreaterThan(0, $h->notifier->recentlySuppressed());
    }

    /** T-NOTIFY-05 */
    public function testSubjectWithUmlautsIsMimeEncoded(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $routeId = RouteHarness::createDraft($h, name: 'Größe Änderung');
        RouteHarness::setupCandidate($h, $routeId);
        RouteHarness::confirm($h, $routeId);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, 'check', 'manual', $ref->waypointsJson, Time::iso($h->clock->now()));
        $h->runs->finish($runId, 'completed', Time::iso($h->clock->now()));
        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(100.0));
        $d = new Deviation('detour', 0, 100, 0, 150, 80.0, $part, $part, $box, [], [], severity: 'major', title: 'Änderung');
        $h->findingsRepo->insert($routeId, $ref->id, $d, $runId, Time::iso($h->clock->now()), true);

        $h->notifier->queueForRun($runId);
        $h->notifier->flush(5);
        self::assertNotEmpty($h->mailer->sent);
        $subject = $h->mailer->sent[0]['subject'];
        self::assertMatchesRegularExpression('/=\\?UTF-8\\?B\\?/', $subject);
    }

    /** T-NOTIFY-07 */
    public function testTechnicalAlertDedupedWithin24Hours(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        self::assertTrue($h->notifier->queueTechnicalAlert('circuit_open', 'Circuit offen'));
        self::assertFalse($h->notifier->queueTechnicalAlert('circuit_open', 'Circuit offen erneut'));
        self::assertNotNull($h->meta->get('alert.circuit_open.last'));
        $h->notifier->flush(5);
        self::assertSame(1, $h->mailer->count());
    }
}