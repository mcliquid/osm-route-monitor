<?php

declare(strict_types=1);

/**
 * @var \App\Repository\RouteRecord $route
 * @var \App\Support\Format $fmt
 * @var list<string> $profiles
 * @var int $intervalMin
 * @var int $intervalMax
 * @var bool $hasReference
 * @var list<\App\Repository\RunRecord> $runs
 * @var array<int,int> $requestCounts
 * @var int $openMajor
 * @var int $openMinor
 * @var ?\App\Repository\RunRecord $activeRun
 * @var string $csrfToken
 */
$id = $route->id;
?>
<section class="card">
    <div class="card-head">
        <h1><?= e($route->name) ?></h1>
        <span class="badge"><?= e($route->isDeleted() ? 'Im Papierkorb' : $fmt->status($route->status)) ?></span>
    </div>
    <?php if ($route->description !== ''): ?>
        <p class="description"><?= e($route->description) ?></p>
    <?php endif; ?>
    <dl class="facts">
        <dt>Länge</dt><dd><?= e($fmt->km($route->gpxLengthM)) ?></dd>
        <dt>Rundkurs</dt><dd><?= e($fmt->yesNo($route->isLoop)) ?></dd>
        <dt>Profil</dt><dd><?= e($route->profile) ?></dd>
        <dt>Prüfintervall</dt><dd><?= e($route->checkIntervalDays) ?> Tage</dd>
        <dt>Letzte Prüfung</dt><dd><?= e($fmt->dateTime($route->lastCheckAt)) ?></dd>
        <dt>Nächster Termin</dt><dd><?= e($fmt->dateTime($route->nextCheckAt)) ?></dd>
        <dt>Offene Meldungen</dt>
        <dd>
            <?php if ($openMajor + $openMinor === 0): ?>
                keine
            <?php else: ?>
                <a href="/findings"><?= e($openMajor) ?> wesentlich / <?= e($openMinor) ?> gering</a>
            <?php endif; ?>
        </dd>
        <dt>Hochgeladen</dt><dd><?= e($fmt->dateTime($route->createdAt)) ?> (<?= e($route->gpxOriginalName) ?>)</dd>
    </dl>
    <?php if ($route->isDeleted()): ?>
        <p class="alert alert-warning">Diese Route wurde am <?= e($fmt->dateTime($route->deletedAt)) ?> in den Papierkorb verschoben.</p>
    <?php elseif (in_array($route->status, ['draft', 'setup_failed', 'awaiting_confirmation', 'setup_running'], true)): ?>
        <p class="muted">
            <?php if ($route->status === 'awaiting_confirmation'): ?>
                Referenzkandidat wartet auf Bestätigung.
            <?php elseif ($route->status === 'setup_failed'): ?>
                Die Einrichtung ist fehlgeschlagen.
            <?php elseif ($route->status === 'setup_running'): ?>
                Die Einrichtung läuft.
            <?php else: ?>
                Die Route ist angelegt und muss eingerichtet werden.
            <?php endif; ?>
            <a href="/routes/<?= e($id) ?>/setup">Zur Einrichtung</a>
        </p>
    <?php endif; ?>

    <?php if (!$route->isDeleted()): ?>
        <div class="button-row actions-row">
            <?php if ($route->status === 'active'): ?>
                <form method="post" action="/routes/<?= e($id) ?>/check" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <label class="inline-check"><input type="checkbox" name="force" value="1"> Auch bei unverändertem Datenstand</label>
                    <button type="submit">Jetzt prüfen</button>
                </form>
                <form method="post" action="/routes/<?= e($id) ?>/pause" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit">Pausieren</button>
                </form>
                <form method="post" action="/routes/<?= e($id) ?>/rebase" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit">Neue Referenz erstellen</button>
                </form>
            <?php elseif ($route->status === 'paused'): ?>
                <form method="post" action="/routes/<?= e($id) ?>/resume" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit">Fortsetzen</button>
                </form>
            <?php endif; ?>
            <a class="button" href="/routes/<?= e($id) ?>/setup">Einrichtung</a>
        </div>
        <?php if ($activeRun !== null): ?>
            <p class="muted">Aktiver Lauf: <a href="/runs/<?= e($activeRun->id) ?>">#<?= e($activeRun->id) ?></a>
                (<?= e($fmt->runStatus($activeRun->status)) ?>, <?= e($activeRun->chunksDone) ?>/<?= e($activeRun->chunksTotal) ?> Chunks)</p>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Karte</h2>
    <div id="route-map" class="map" data-route-id="<?= e($id) ?>" data-geometry="<?= e($route->gpxGeometry) ?>" role="img" aria-label="Verlauf der Route"></div>
    <noscript><p class="muted">Die Karte benötigt JavaScript.</p></noscript>
    <ul class="legend plain-list">
        <li>Grau gestrichelt: GPX</li>
        <li>Blau: Referenz</li>
        <li>Orange: aktuelles Routing</li>
    </ul>
</section>

<section class="card section-gap">
    <h2>Läufe</h2>
    <?php if ($runs === []): ?>
        <p class="muted">Noch keine Läufe.</p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr>
                <th>Datum</th>
                <th>Trigger</th>
                <th>Status</th>
                <th>Ergebnis</th>
                <th>Datenstand</th>
                <th>Engine</th>
                <th>Anfragen</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($runs as $run): ?>
                <tr>
                    <td><a href="/runs/<?= e($run->id) ?>"><?= e($fmt->dateTime($run->queuedAt)) ?></a></td>
                    <td><?= e($fmt->runTrigger($run->trigger)) ?></td>
                    <td><?= e($fmt->runStatus($run->status)) ?></td>
                    <td><?= e($fmt->runOutcome($run->outcome)) ?></td>
                    <td><?= e($fmt->dateTime($run->dataTimestamp)) ?></td>
                    <td><?= e($run->engineVersion ?? '–') ?></td>
                    <td><?= e($requestCounts[$run->id] ?? 0) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Downloads</h2>
    <ul class="plain-list">
        <li><a href="/download/routes/<?= e($id) ?>/original.gpx">Original-GPX</a></li>
        <?php if ($hasReference): ?>
            <li><a href="/download/routes/<?= e($id) ?>/reference.gpx">Referenz (GPX)</a></li>
            <li><a href="/download/routes/<?= e($id) ?>/current.gpx">Aktuelles Routing (GPX)</a></li>
        <?php endif; ?>
    </ul>
</section>

<?php if (!$route->isDeleted()): ?>
    <section class="card section-gap">
        <h2>Bearbeiten</h2>
        <form method="post" action="/routes/<?= e($id) ?>/rename" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <label for="name">Name</label>
            <input type="text" id="name" name="name" value="<?= e($route->name) ?>" maxlength="120" required>
            <label for="description">Beschreibung</label>
            <textarea id="description" name="description" rows="3" maxlength="2000"><?= e($route->description) ?></textarea>
            <label for="interval_days">Prüfintervall in Tagen (<?= e($intervalMin) ?>–<?= e($intervalMax) ?>)</label>
            <input type="number" id="interval_days" name="interval_days" value="<?= e($route->checkIntervalDays) ?>" min="<?= e($intervalMin) ?>" max="<?= e($intervalMax) ?>" required>
            <div class="button-row"><button type="submit">Speichern</button></div>
        </form>
    </section>

    <section class="card section-gap">
        <h2>Löschen</h2>
        <p class="muted">Die Route wird in den Papierkorb verschoben und pausiert. Laufende Prüfungen werden abgebrochen.</p>
        <form method="post" action="/routes/<?= e($id) ?>/delete" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <div class="button-row"><button type="submit" class="danger">In den Papierkorb</button></div>
        </form>
    </section>
<?php else: ?>
    <section class="card section-gap">
        <h2>Papierkorb</h2>
        <form method="post" action="/routes/<?= e($id) ?>/restore" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <div class="button-row"><button type="submit">Wiederherstellen</button></div>
        </form>
        <hr>
        <p class="muted">Endgültiges Löschen entfernt die Route mit allen Daten und der GPX-Datei unwiderruflich.
            Zur Bestätigung den Routennamen eingeben.</p>
        <form method="post" action="/routes/<?= e($id) ?>/purge" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <label for="confirm_name">Routenname: <strong><?= e($route->name) ?></strong></label>
            <input type="text" id="confirm_name" name="confirm_name" autocomplete="off" required>
            <div class="button-row"><button type="submit" class="danger">Endgültig löschen</button></div>
        </form>
    </section>
<?php endif; ?>
