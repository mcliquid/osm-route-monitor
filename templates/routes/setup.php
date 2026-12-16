<?php

declare(strict_types=1);

/**
 * @var \App\Repository\RouteRecord $route
 * @var ?\App\Repository\ReferenceRecord $candidate
 * @var ?\App\Repository\RunRecord $setupRun
 * @var ?\App\Repository\WaypointSetRecord $waypointSet
 * @var ?\App\Planning\WaypointPlan $plan
 * @var string $csrfToken
 * @var \App\Support\Format $fmt
 */

$id = $route->id;
$waypointsJson = '[]';
if ($plan !== null) {
    $rows = [];
    foreach ($plan->waypoints as $w) {
        $rows[] = [
            'lat' => $w->point->lat,
            'lon' => $w->point->lon,
            'locked' => $w->locked,
            'risky' => $w->risky,
            'suspicious' => $w->suspicious,
        ];
    }
    $waypointsJson = json_encode($rows, JSON_THROW_ON_ERROR);
}
$activeSetup = $setupRun !== null && $setupRun->isActive();
?>
<section class="card">
    <div class="card-head">
        <h1>Einrichtung: <?= e($route->name) ?></h1>
        <span class="badge"><?= e($fmt->status($route->status)) ?></span>
    </div>
    <p class="muted"><a href="/routes/<?= e($id) ?>">Zurück zur Route</a></p>

    <?php if ($setupRun !== null): ?>
        <p>
            Letzter Setup-Lauf:
            <a href="/runs/<?= e($setupRun->id) ?>">#<?= e($setupRun->id) ?></a>
            – <?= e($fmt->runStatus($setupRun->status)) ?>
            (<?= e($setupRun->chunksDone) ?>/<?= e($setupRun->chunksTotal) ?> Chunks)
        </p>
    <?php endif; ?>

    <?php if (!$activeSetup && $candidate === null): ?>
        <form method="post" action="/routes/<?= e($id) ?>/setup/start" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="mode" value="auto">
            <div class="button-row">
                <button type="submit"><?= e($route->status === 'setup_failed' ? 'Erneut einrichten' : 'Einrichtung starten') ?></button>
            </div>
        </form>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Karte und Stützpunkte</h2>
    <div
        id="setup-map"
        class="map"
        data-route-id="<?= e($id) ?>"
        data-gpx="<?= e($route->gpxGeometry) ?>"
        data-candidate="<?= e($candidate?->geometry ?? '') ?>"
        data-waypoints="<?= e($waypointsJson) ?>"
        role="img"
        aria-label="Setup-Karte mit Stützpunkten"
    ></div>
    <noscript><p class="muted">Kartenbearbeitung benötigt JavaScript. Speichern der Stützpunkte ist nur mit JS möglich.</p></noscript>
    <ul class="legend plain-list">
        <li>Grau gestrichelt: GPX</li>
        <li>Blau: Referenzkandidat</li>
        <li>Nummerierte Marker: Stützpunkte (gelb = riskant, rot = verdächtig)</li>
    </ul>

    <h3>Stützpunktliste</h3>
    <ol id="waypoint-list" class="plain-list waypoint-list"></ol>

    <?php if ($candidate !== null && $candidate->gpxDivergence !== []): ?>
        <h3>GPX-Divergenzen</h3>
        <ul class="plain-list">
            <?php foreach ($candidate->gpxDivergence as $div): ?>
                <li>
                    ab <?= e($fmt->km((float) ($div['from_m'] ?? 0))) ?>,
                    Länge <?= e($fmt->km((float) ($div['length_m'] ?? 0))) ?>
                    <?php if (isset($div['max_distance_m'])): ?>
                        (max. Abstand <?= e(number_format((float) $div['max_distance_m'], 0, ',', '.')) ?> m)
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form method="post" action="/setup/waypoints" id="waypoint-save-form" class="form section-gap">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="route_id" value="<?= e($id) ?>">
        <input type="hidden" name="waypoints" id="waypoints-field" value="<?= e($waypointsJson) ?>">
        <div class="button-row">
            <button type="submit"<?php if ($activeSetup): ?> disabled<?php endif; ?>>Stützpunkte speichern &amp; neu berechnen</button>
        </div>
    </form>
</section>

<?php if ($candidate !== null): ?>
    <section class="card section-gap">
        <h2>Referenz bestätigen</h2>
        <dl class="facts">
            <dt>Länge</dt><dd><?= e($fmt->km($candidate->lengthM)) ?></dd>
            <dt>Engine</dt><dd><?= e($candidate->engineVersion) ?></dd>
            <dt>Profil</dt><dd><?= e($candidate->profile) ?></dd>
            <dt>Datenstand</dt><dd><?= e($fmt->dateTime($candidate->dataTimestamp)) ?></dd>
        </dl>
        <form method="post" action="/setup/confirm" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="route_id" value="<?= e($id) ?>">
            <input type="hidden" name="reference_id" value="<?= e($candidate->id) ?>">
            <label class="inline-check">
                <input type="checkbox" name="reviewed" value="1" required>
                Ich habe den Kandidaten auf der Karte geprüft und bestätige ihn als Referenz.
            </label>
            <div class="button-row">
                <button type="submit"<?php if ($activeSetup): ?> disabled<?php endif; ?>>Referenz bestätigen</button>
            </div>
        </form>
    </section>
<?php endif; ?>
