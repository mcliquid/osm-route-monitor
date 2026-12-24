<?php

declare(strict_types=1);

/**
 * Local functional smoke: draft GPX → setup → confirm → check with detour → mail pending.
 * Requires dev dependencies (composer install). Not shipped in release.zip.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Routing\DataVersion;
use App\Support\Time;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\JobHarness;
use App\Tests\Support\RouteHarness;

$failed = false;
$step = static function (string $label, callable $fn) use (&$failed): void {
    try {
        $fn();
        echo "[OK] {$label}\n";
    } catch (Throwable $e) {
        $failed = true;
        echo "[FAIL] {$label}: {$e->getMessage()}\n";
    }
};

$fake = RouteHarness::fakeForLine(5000.0);
$h = new JobHarness(fake: $fake);
$routeId = 0;

$step('GPX-Upload (Entwurf)', function () use ($h, &$routeId): void {
    $routeId = RouteHarness::createDraft($h, GeoFactory::line(5000.0), 'Funktionstest');
    if ($h->routes->find($routeId)?->status !== 'draft') {
        throw new RuntimeException('expected draft');
    }
});

$refId = 0;
$step('Referenz-Einrichtung (Setup)', function () use ($h, $routeId, &$refId): void {
    $refId = RouteHarness::setupCandidate($h, $routeId);
    if ($h->references->find($refId)?->status !== 'candidate') {
        throw new RuntimeException('expected candidate');
    }
});

$step('Referenz bestätigen', function () use ($h, $routeId, $refId): void {
    RouteHarness::confirm($h, $routeId, $refId);
    if ($h->routes->find($routeId)?->status !== 'active') {
        throw new RuntimeException('expected active');
    }
});

$step('Manuelle Prüfung mit Abweichung und E-Mail', function () use ($h, $fake, $routeId): void {
    $fake->addDetour(1500.0, 2500.0, RouteHarness::detourNorth(1500.0, 2500.0, 150.0), 'highway=track', false);
    $fake->setDataVersion(new DataVersion('fp-functional', Time::parse('2027-01-10T00:00:00Z')));
    $result = $h->scheduler->enqueueManual($routeId, true);
    if (!$result->ok()) {
        throw new RuntimeException($result->message);
    }
    $h->drain(budgetS: 400, maxSlices: 400);

    $finding = $h->db->fetchOne('SELECT * FROM findings WHERE route_id = ?', [$routeId]);
    if ($finding === null) {
        throw new RuntimeException('no finding');
    }
    if ($h->mailer->count() < 1) {
        throw new RuntimeException('no mail sent');
    }
    $run = $h->db->fetchOne(
        "SELECT status, outcome FROM runs WHERE route_id = ? ORDER BY id DESC LIMIT 1",
        [$routeId],
    );
    if (($run['status'] ?? '') !== 'completed' || ($run['outcome'] ?? '') !== 'deviations') {
        throw new RuntimeException('run not completed with deviations');
    }
});

echo $failed ? "\nFunctional flow FAILED.\n" : "\nFunctional flow OK.\n";
exit($failed ? 1 : 0);