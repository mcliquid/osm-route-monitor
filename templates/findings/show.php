<?php

declare(strict_types=1);

/**
 * @var \App\Repository\FindingRecord $finding
 * @var ?\App\Repository\RouteRecord $route
 * @var ?array<string,mixed> $cause
 * @var bool $legacyTitleHint
 * @var list<array{label:string,url:string}> $externalLinks
 * @var list<string> $actions
 * @var string $csrfToken
 * @var \App\Support\Format $fmt
 */

use App\Attribution\CauseRelevance;
use App\Attribution\CauseResult;
use App\Attribution\LinkBuilder;
use App\Finding\FindingStateMachine;

$id = $finding->id;
$tierLabel = static function (string $tier): string {
    return match ($tier) {
        CauseRelevance::LIKELY => 'Naheliegend',
        CauseRelevance::POSSIBLE => 'Möglich',
        default => 'Unwahrscheinlich',
    };
};
$lineLabel = static function (string $line): string {
    return match ($line) {
        'ref' => 'bisherige Strecke',
        'cur' => 'neue Strecke',
        'unknown' => 'Streckenseite unbekannt',
        default => 'gemeinsamer Abschnitt',
    };
};
?>
<section class="card">
    <div class="card-head">
        <h1><?= e($finding->title) ?></h1>
        <span class="badge"><?= e($fmt->findingState($finding->state)) ?></span>
    </div>
    <?php if ($legacyTitleHint ?? false): ?>
        <p class="muted">Hinweis: Formulierungen wie „statt … jetzt …“ in älteren Titeln beschreiben zwei verschiedene Streckenabschnitte, keine Tagänderung am selben OSM-Objekt.</p>
    <?php endif; ?>
    <?php if ($route !== null): ?>
        <p>Route: <a href="/routes/<?= e($route->id) ?>"><?= e($route->name) ?></a></p>
    <?php endif; ?>
    <dl class="facts">
        <dt>Art</dt><dd><?= e($fmt->findingKind($finding->kind)) ?></dd>
        <dt>Schweregrad</dt><dd><?= e($fmt->findingSeverity($finding->severity)) ?></dd>
        <dt>Bereich</dt><dd><?= e($fmt->km($finding->refFromM)) ?>–<?= e($fmt->km($finding->refToM)) ?></dd>
        <dt>Δ Länge</dt><dd><?= e(number_format($finding->deltaLengthM, 0, ',', '.')) ?> m</dd>
        <dt>Max. Abstand</dt><dd><?= e(number_format($finding->maxDistanceM, 0, ',', '.')) ?> m</dd>
        <dt>Erkannt</dt><dd><?= e($fmt->dateTime($finding->createdAt)) ?></dd>
        <dt>Zuletzt gesehen</dt><dd><?= e($fmt->dateTime($finding->updatedAt)) ?></dd>
    </dl>
</section>

<section class="card section-gap">
    <h2>Karte</h2>
    <div id="finding-map" class="map" data-finding-id="<?= e($id) ?>" role="img" aria-label="Kartenausschnitt der Meldung"></div>
    <noscript><p class="muted">Die Karte benötigt JavaScript.</p></noscript>
</section>

<section class="card section-gap">
    <h2>Mögliche Ursachen</h2>
    <?php if ($cause === null || ($cause['status'] ?? '') === CauseResult::STATUS_RUNNING): ?>
        <p class="muted">Noch nicht untersucht.</p>
        <form method="post" action="/findings/<?= e($id) ?>/cause" class="form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <p class="muted">Der betroffene Streckenabschnitt (bisherige und neue Linie) wird zur Auswertung an overpass-api.de übermittelt. Es erfolgen höchstens fünf zusätzliche Anfragen (Overpass und OSM-API), keine an BRouter.</p>
            <div class="button-row"><button type="submit">Ursache untersuchen</button></div>
        </form>
    <?php else: ?>
        <p class="muted">Untersucht: <?= e($fmt->dateTime($cause['t1'] ?? '')) ?> – <?= e($fmt->dateTime($cause['t2'] ?? '')) ?> · Korridor 25&nbsp;m um bisherige und neue Linie</p>
        <?php foreach ($cause['notes'] ?? [] as $note): ?>
            <p class="muted"><?= e((string) $note) ?></p>
        <?php endforeach; ?>
        <?php if (($cause['status'] ?? '') === CauseResult::STATUS_ERROR): ?>
            <p class="error"><?= e((string) ($cause['error'] ?? 'Die Untersuchung ist fehlgeschlagen.')) ?></p>
            <form method="post" action="/findings/<?= e($id) ?>/cause" class="form section-gap">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="button-row"><button type="submit">Erneut untersuchen</button></div>
            </form>
        <?php elseif (($cause['status'] ?? '') === CauseResult::STATUS_EMPTY): ?>
            <p>Im Zeitraum wurde auf beiden Linien keine routingrelevante OSM-Änderung gefunden. Möglich sind eine ältere Änderung, ein geändertes Routingprofil, eine Engine-Änderung oder eine Änderung abseits der Linien.</p>
        <?php else: ?>
            <?php
            $currentTier = '';
            foreach ($cause['items'] ?? [] as $item):
                if (!is_array($item)) {
                    continue;
                }
                $tier = (string) ($item['tier'] ?? '');
                if ($tier !== $currentTier) {
                    if ($currentTier !== '') {
                        echo '</ul>';
                    }
                    $currentTier = $tier;
                    echo '<h3>' . e($tierLabel($tier)) . '</h3><ul class="cause-list">';
                }
                $type = (string) ($item['type'] ?? 'object');
                $oid = (int) ($item['id'] ?? 0);
                ?>
                <li class="cause-item">
                    <p><strong><?= e(ucfirst($type) . ' ' . $oid) ?></strong> · <?= e($lineLabel((string) ($item['line'] ?? ''))) ?></p>
                    <?php foreach ($item['tag_changes'] ?? [] as $chg): ?>
                        <?php if (!is_array($chg)) {
                            continue;
                        } ?>
                        <p>Nachgewiesen: <?= e((string) ($chg['key'] ?? '')) ?>: <?= e((string) ($chg['before'] ?? '(nicht gesetzt)')) ?> → <?= e((string) ($chg['after'] ?? '(entfernt)')) ?></p>
                    <?php endforeach; ?>
                    <?php if (!empty($item['member_change']) && ($item['tag_changes'] ?? []) === []): ?>
                        <p>Nachgewiesen: Relationsmitglieder geändert</p>
                    <?php endif; ?>
                    <?php if (($item['geometry'] ?? '') !== 'unchanged'): ?>
                        <p>Geometrie: <?= e((string) ($item['geometry'] ?? '')) ?></p>
                    <?php endif; ?>
                    <p class="muted"><?= e((string) ($item['rule'] ?? '')) ?></p>
                    <?php if (!empty($item['changeset_id'])): ?>
                        <p>Changeset <?= e((string) $item['changeset_id']) ?>
                            <?php if (!empty($item['changeset_unclear'])): ?>(Zuordnung unsicher)<?php endif; ?>
                            <?php if (!empty($item['user'])): ?> · <?= e((string) $item['user']) ?><?php endif; ?>
                            <?php if (!empty($item['timestamp'])): ?> · <?= e($fmt->dateTime((string) $item['timestamp'])) ?><?php endif; ?>
                            <?php if (!empty($item['comment'])): ?> · „<?= e((string) $item['comment']) ?>“<?php endif; ?>
                        </p>
                    <?php elseif (!empty($item['changeset_unclear'])): ?>
                        <p class="muted"><?= e(!empty($item['version_gap'])
                            ? \App\Attribution\CauseAnalyzer::VERSION_GAP_NOTE
                            : 'Changeset unbekannt (siehe Objekthistorie).') ?></p>
                    <?php endif; ?>
                    <p class="link-row">
                        <a href="<?= e(LinkBuilder::object($type, $oid)) ?>" rel="noopener noreferrer">OSM</a>
                        <?php if (!empty($item['changeset_id'])): ?>
                            <a href="<?= e(LinkBuilder::osmcha((int) $item['changeset_id'])) ?>" rel="noopener noreferrer">OSMCha</a>
                        <?php endif; ?>
                        <a href="<?= e(LinkBuilder::history($type, $oid)) ?>" rel="noopener noreferrer">Historie</a>
                        <a href="<?= e(LinkBuilder::josmLoadObject($type, $oid)) ?>" rel="noopener noreferrer">JOSM</a>
                    </p>
                </li>
            <?php endforeach; ?>
            <?php if ($currentTier !== ''): ?>
                </ul>
            <?php endif; ?>
            <?php if ((int) ($cause['unlikely_count'] ?? 0) > 0): ?>
                <p class="muted">▸ <?= e((string) (int) $cause['unlikely_count']) ?> weitere Änderungen ohne erkennbaren Routingbezug</p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Externe Links</h2>
    <p class="muted">Zusätzliche Links zur manuellen Nachforschung in OpenStreetMap.</p>
    <?php if ($externalLinks === []): ?>
        <p class="muted">Keine Kartendaten für Links vorhanden.</p>
    <?php else: ?>
        <ul class="plain-list link-stack">
            <?php foreach ($externalLinks as $link): ?>
                <li><a href="<?= e($link['url']) ?>" rel="noopener noreferrer"><?= e($link['label']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Aktionen</h2>
    <?php if ($actions === []): ?>
        <p class="muted">Keine Aktionen in diesem Zustand.</p>
    <?php else: ?>
        <?php foreach ($actions as $action): ?>
            <form method="post" action="/findings/<?= e($id) ?>/transition" class="form action-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="<?= e($action) ?>">
                <h3><?= e(FindingStateMachine::actionLabel($action)) ?></h3>
                <label for="note-<?= e($action) ?>">Notiz (optional)</label>
                <textarea id="note-<?= e($action) ?>" name="note" rows="2" maxlength="2000"></textarea>
                <div class="button-row"><button type="submit"><?= e(FindingStateMachine::actionLabel($action)) ?></button></div>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
</section>