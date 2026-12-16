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
    private function seedRunEvents(JobHarness $h, array $events): int
    {
        $routeId = RouteHarness::activeRoute($h, GeoFactory::line(3000.0), 'Mallorca 312');
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', Time::iso($h->clock->now()));
        $h->runs->markStarted($runId, 'comparing', Time::iso($h->clock->now()));
        $h->runs->finish($runId, 'completed', Time::iso($h->clock->now()));
        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(200.0));

        foreach ($events as $i => $event) {
            $severity = $event['severity'] ?? 'major';
            $d = new Deviation('detour', 100.0 * $i, 100.0 * $i + 200, 100.0 * $i, 100.0 * $i + 300, 80.0, $part, $part, $box, [], [], severity: $severity, title: 'Abweichung ' . $i);
            $devId = $h->deviations->insert($runId, $d);
            $findingId = $h->findingsRepo->insert(
                $routeId,
                $ref->id,
                'detour',
                $severity,
                'Abweichung ' . $i,
                100.0 * $i,
                100.0 * $i + 200,
                $runId,
                $devId,
                $d->fingerprint(),
                Time::iso($h->clock->now()),
            );
            $h->deviations->setFinding($devId, $findingId);
            $type = $event['type'];
            $from = $event['from'] ?? null;
            $to = $event['to'] ?? 'open';
            $h->findingsRepo->addEvent($findingId, Time::iso($h->clock->now()), $type, $from, $to, 'system', $runId, '', [
                'kind' => 'detour',
                'severity' => $severity,
                'deviation_id' => $devId,
            ]);
            if ($type === 'resolved') {
                $h->findingsRepo->resolve($findingId, $runId, Time::iso($h->clock->now()));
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
        $runId = $this->seedRunEvents($h, [
            ['type' => 'detected', 'severity' => 'major'],
            ['type' => 'detected', 'severity' => 'major'],
            ['type' => 'detected', 'severity' => 'minor'],
            ['type' => 'resolved', 'severity' => 'major', 'from' => 'open', 'to' => 'resolved'],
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
        $runId = $this->seedRunEvents($h, [
            ['type' => 'seen', 'severity' => 'major'],
        ]);
        self::assertNull($h->notifier->queueForRun($runId));
        self::assertSame(0, $h->notifier->flush(5));
        self::assertSame(0, $h->mailer->count());
    }

    /** T-NOTIFY-03 */
    public function testFailedMailIsRetried(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $runId = $this->seedRunEvents($h, [['type' => 'detected', 'severity' => 'major']]);
        $h->notifier->queueForRun($runId);
        $h->mailer->succeed = false;
        self::assertSame(0, $h->notifier->flush(5));
        $row = $h->db->fetchOne("SELECT status, attempts FROM notifications WHERE run_id = ?", [$runId]);
        self::assertSame('failed', $row['status'] ?? null);
        self::assertSame(1, (int) ($row['attempts'] ?? 0));

        $h->mailer->succeed = true;
        self::assertSame(1, $h->notifier->flush(5));
        self::assertSame('sent', $h->db->fetchValue("SELECT status FROM notifications WHERE run_id = ?", [$runId]));
    }

    /** T-NOTIFY-04 */
    public function testDailyMailLimitSuppresses(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0), configExtra: [
            'limits' => ['mail_per_day' => 1],
        ]);
        $run1 = $this->seedRunEvents($h, [['type' => 'detected', 'severity' => 'major']]);
        $h->notifier->queueForRun($run1);
        self::assertSame(1, $h->notifier->flush(5));

        $run2 = $this->seedRunEvents($h, [['type' => 'detected', 'severity' => 'major']]);
        $h->notifier->queueForRun($run2);
        self::assertSame(0, $h->notifier->flush(5));
        self::assertSame('suppressed', $h->db->fetchValue("SELECT status FROM notifications WHERE run_id = ?", [$run2]));
        self::assertGreaterThan(0, $h->notifier->recentlySuppressed());
    }

    /** T-NOTIFY-05 */
    public function testSubjectWithUmlautsIsMimeEncoded(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        // Rename route to include umlauts.
        $routeId = RouteHarness::createDraft($h, name: 'Größe Änderung');
        RouteHarness::setupCandidate($h, $routeId);
        RouteHarness::confirm($h, $routeId);
        $ref = $h->references->current($routeId);
        self::assertNotNull($ref);
        $runId = $h->runs->insert($routeId, $ref->id, $ref->waypointSetId, 'manual', Time::iso($h->clock->now()));
        $h->runs->finish($runId, 'completed', Time::iso($h->clock->now()));
        $box = new BoundingBox(39.59, 2.89, 39.61, 2.91);
        $part = Polyline::encode(GeoFactory::line(100.0));
        $d = new Deviation('detour', 0, 100, 0, 150, 80.0, $part, $part, $box, [], [], severity: 'major', title: 'Änderung');
        $devId = $h->deviations->insert($runId, $d);
        $fid = $h->findingsRepo->insert($routeId, $ref->id, 'detour', 'major', 'Änderung', 0, 100, $runId, $devId, $d->fingerprint(), Time::iso($h->clock->now()));
        $h->findingsRepo->addEvent($fid, Time::iso($h->clock->now()), 'detected', null, 'open', 'system', $runId, '', [
            'kind' => 'detour', 'severity' => 'major', 'deviation_id' => $devId,
        ]);

        $h->notifier->queueForRun($runId);
        $h->notifier->flush(5);
        self::assertNotEmpty($h->mailer->sent);
        $subject = $h->mailer->sent[0]['subject'];
        self::assertMatchesRegularExpression('/=\\?UTF-8\\?B\\?/', $subject);
    }

    /** T-NOTIFY-06 */
    public function testRssIsValidAndSupportsEtag(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        $this->seedRunEvents($h, [
            ['type' => 'detected', 'severity' => 'major'],
            ['type' => 'changed', 'severity' => 'major'],
        ]);
        // FeedBuilder reads feedEvents — need matching event types in DB.
        $built = $h->feed->build();
        $xml = $built['xml'];
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        self::assertSame('rss', $doc->documentElement?->tagName);
        self::assertSame('2.0', $doc->documentElement?->getAttribute('version'));
        self::assertLessThanOrEqual(50, $doc->getElementsByTagName('item')->length);
        self::assertStringContainsString('orm-event-', $xml);
        self::assertStringNotContainsString('<script>', $xml);

        $again = $h->feed->build();
        self::assertSame($built['etag'], $again['etag']);
    }

    /** T-NOTIFY-07 */
    public function testTechnicalAlertDedupedWithin24Hours(): void
    {
        $h = new JobHarness(fake: RouteHarness::fakeForLine(3000.0));
        self::assertTrue($h->notifier->queueTechnicalAlert('circuit_open', 'Circuit offen'));
        self::assertFalse($h->notifier->queueTechnicalAlert('circuit_open', 'Circuit offen erneut'));
        self::assertSame(1, (int) $h->db->fetchValue(
            "SELECT COUNT(*) FROM notifications WHERE kind = 'technical_alert' AND alert_type = 'circuit_open'",
        ));
    }
}
