<?php

declare(strict_types=1);

/**
 * @var \App\Repository\RunRecord $run
 * @var ?\App\Repository\RouteRecord $route
 * @var list<\App\Repository\ChunkRecord> $chunks
 * @var list<\App\Repository\DeviationRecord> $deviations
 * @var \App\Support\Format $fmt
 */
?>
<section class="card">
    <div class="card-head">
        <h1>Lauf #<?= e($run->id) ?></h1>
        <span class="badge"><?= e($fmt->runStatus($run->status)) ?></span>
    </div>
    <?php if ($route !== null): ?>
        <p><a href="/routes/<?= e($route->id) ?>"><?= e($route->name) ?></a></p>
    <?php endif; ?>
    <dl class="facts">
        <dt>Trigger</dt><dd><?= e($fmt->runTrigger($run->trigger)) ?></dd>
        <dt>Ergebnis</dt><dd><?= e($fmt->runOutcome($run->outcome)) ?></dd>
        <dt>Eingereiht</dt><dd><?= e($fmt->dateTime($run->queuedAt)) ?></dd>
        <dt>Gestartet</dt><dd><?= e($fmt->dateTime($run->startedAt)) ?></dd>
        <dt>Beendet</dt><dd><?= e($fmt->dateTime($run->finishedAt)) ?></dd>
        <dt>Chunks</dt><dd><?= e($run->chunksDone) ?>/<?= e($run->chunksTotal) ?></dd>
        <dt>Länge</dt><dd><?= e($run->lengthM === null ? '–' : $fmt->km($run->lengthM)) ?></dd>
        <dt>Datenstand</dt><dd><?= e($fmt->dateTime($run->dataTimestamp)) ?></dd>
        <dt>Engine</dt><dd><?= e($run->engineVersion ?? '–') ?></dd>
        <?php if ($run->errorMessage !== null && $run->errorMessage !== ''): ?>
            <dt>Hinweis</dt><dd><?= e($run->errorMessage) ?></dd>
        <?php endif; ?>
        <?php if (($run->summary['mail_delivery'] ?? '') === 'failed'): ?>
            <dt>Mail</dt>
            <dd class="alert alert-warning"><?= e((string) ($run->summary['mail_delivery_error'] ?? 'Versand fehlgeschlagen')) ?></dd>
        <?php elseif (!empty($run->summary['waiting_for_budget'])): ?>
            <dt>Fortsetzung</dt>
            <dd>Wartet auf Zeitbudget – wird im nächsten Cron-Aufruf fortgesetzt.</dd>
        <?php endif; ?>
    </dl>
</section>

<section class="card section-gap">
    <h2>Karte</h2>
    <div id="run-map" class="map" data-run-id="<?= e($run->id) ?>" role="img" aria-label="Kartenansicht des Laufs"></div>
    <noscript><p class="muted">Die Karte benötigt JavaScript.</p></noscript>
    <ul class="legend plain-list">
        <li>Blau: Referenz</li>
        <li>Orange: Routing dieses Laufs</li>
        <li>Rot / Magenta: Abweichungen</li>
    </ul>
</section>

<section class="card section-gap">
    <h2>Chunks</h2>
    <?php if ($chunks === []): ?>
        <p class="muted">Noch keine Chunks.</p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr><th>#</th><th>Status</th><th>Versuche</th><th>Dauer</th></tr>
            </thead>
            <tbody>
            <?php foreach ($chunks as $chunk): ?>
                <tr>
                    <td><?= e($chunk->chunkIndex) ?></td>
                    <td><?= e($chunk->status) ?></td>
                    <td><?= e($chunk->attempts) ?></td>
                    <td><?= e($chunk->durationMs === null ? '–' : $chunk->durationMs . ' ms') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Abweichungen</h2>
    <?php if ($deviations === []): ?>
        <p class="muted">Keine Abweichungen in diesem Lauf.</p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr><th>Art</th><th>Bereich</th><th>Δ Länge</th><th>Schwere</th><th>Meldung</th></tr>
            </thead>
            <tbody>
            <?php foreach ($deviations as $d): ?>
                <tr>
                    <td><?= e($fmt->findingKind($d->kind)) ?></td>
                    <td><?= e($fmt->km($d->refFromM)) ?>–<?= e($fmt->km($d->refToM)) ?></td>
                    <td><?= e(number_format($d->deltaLengthM, 0, ',', '.')) ?> m</td>
                    <td><?= e($fmt->findingSeverity($d->severity)) ?></td>
                    <td>
                        <?php if ($d->findingId !== null): ?>
                            <a href="/findings/<?= e($d->findingId) ?>">#<?= e($d->findingId) ?></a>
                        <?php else: ?>
                            –
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
