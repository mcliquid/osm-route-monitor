<?php

declare(strict_types=1);

/**
 * @var \App\Repository\FindingRecord $finding
 * @var ?\App\Repository\RouteRecord $route
 * @var ?\App\Repository\DeviationRecord $deviation
 * @var ?\App\Repository\AttributionRecord $attribution
 * @var list<\App\Repository\CandidateRecord> $candidates
 * @var array<int,\App\Repository\ChangesetRecord> $changesets
 * @var list<\App\Repository\FindingEventRecord> $events
 * @var list<string> $actions
 * @var string $csrfToken
 * @var \App\Support\Format $fmt
 */

use App\Attribution\LinkBuilder;
use App\Finding\FindingStateMachine;
use App\Geo\BoundingBox;

$id = $finding->id;
?>
<section class="card">
    <div class="card-head">
        <h1><?= e($finding->title) ?></h1>
        <span class="badge"><?= e($fmt->findingState($finding->state)) ?></span>
    </div>
    <?php if ($route !== null): ?>
        <p>Route: <a href="/routes/<?= e($route->id) ?>"><?= e($route->name) ?></a></p>
    <?php endif; ?>
    <dl class="facts">
        <dt>Art</dt><dd><?= e($fmt->findingKind($finding->kind)) ?></dd>
        <dt>Schweregrad</dt><dd><?= e($fmt->findingSeverity($finding->severity)) ?></dd>
        <dt>Mögliche Ursache</dt><dd><?= e($fmt->likelyCause($finding->likelyCause)) ?></dd>
        <dt>Bereich</dt><dd><?= e($fmt->km($finding->refFromM)) ?>–<?= e($fmt->km($finding->refToM)) ?></dd>
        <?php if ($deviation !== null): ?>
            <dt>Δ Länge</dt><dd><?= e(number_format($deviation->deltaLengthM, 0, ',', '.')) ?> m</dd>
            <dt>Max. Abstand</dt><dd><?= e(number_format($deviation->maxDistanceM, 0, ',', '.')) ?> m</dd>
        <?php endif; ?>
        <dt>Erkannt</dt><dd><?= e($fmt->dateTime($finding->createdAt)) ?></dd>
        <dt>Zuletzt gesehen</dt><dd><?= e($fmt->dateTime($finding->updatedAt)) ?></dd>
        <?php if ($finding->ignoreUntil !== null): ?>
            <dt>Ignorieren bis</dt><dd><?= e($fmt->dateTime($finding->ignoreUntil)) ?></dd>
        <?php endif; ?>
    </dl>
</section>

<section class="card section-gap">
    <h2>Karte</h2>
    <div id="finding-map" class="map" data-finding-id="<?= e($id) ?>" role="img" aria-label="Kartenausschnitt der Meldung"></div>
    <noscript><p class="muted">Die Karte benötigt JavaScript.</p></noscript>
</section>

<section class="card section-gap">
    <h2>Kandidaten</h2>
    <?php if ($candidates === []): ?>
        <p class="muted">
            <?php if ($attribution === null): ?>
                Noch keine Ursachenanalyse.
            <?php else: ?>
                Status: <?= e($attribution->status) ?>
                <?php if ($attribution->errorMessage !== null && $attribution->errorMessage !== ''): ?>
                    – <?= e($attribution->errorMessage) ?>
                <?php endif; ?>
            <?php endif; ?>
        </p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr>
                <th>Objekt</th>
                <th>Aktion</th>
                <th>Tag-Diff</th>
                <th>Geometrie</th>
                <th>Abstand</th>
                <th>Score</th>
                <th>Changeset</th>
                <th>Links</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($candidates as $c): ?>
                <?php
                $cs = $c->changesetId !== null ? ($changesets[$c->changesetId] ?? null) : null;
                $select = [substr($c->osmType, 0, 1) . $c->osmId];
                $box = $deviation !== null ? BoundingBox::fromJson($deviation->bbox) : null;
                ?>
                <tr>
                    <td><?= e($c->osmType) ?>/<?= e($c->osmId) ?></td>
                    <td><?= e($c->action) ?></td>
                    <td class="tag-diff">
                        <?php foreach ($c->tagDiff['added'] as $k => $v): ?>
                            <div class="tag-added">+ <?= e($k) ?>=<?= e($v) ?></div>
                        <?php endforeach; ?>
                        <?php foreach ($c->tagDiff['removed'] as $k => $v): ?>
                            <div class="tag-removed">− <?= e($k) ?>=<?= e($v) ?></div>
                        <?php endforeach; ?>
                        <?php foreach ($c->tagDiff['changed'] as $k => $pair): ?>
                            <div class="tag-changed"><?= e($k) ?>: <?= e($pair[0]) ?> → <?= e($pair[1]) ?></div>
                        <?php endforeach; ?>
                    </td>
                    <td><?= e($fmt->yesNo($c->geometryChanged)) ?></td>
                    <td><?= e(number_format($c->distanceM, 0, ',', '.')) ?> m</td>
                    <td><?= e(number_format($c->score, 2, ',', '.')) ?></td>
                    <td>
                        <?php if ($c->changesetId !== null): ?>
                            #<?= e($c->changesetId) ?>
                            <?php if ($cs !== null): ?>
                                <span class="muted">(<?= e($cs->user ?? '?') ?>, <?= e($fmt->dateTime($cs->createdAt)) ?>)</span>
                                <?php if ($cs->comment !== null && $cs->comment !== ''): ?>
                                    <div class="muted"><?= e($cs->comment) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php else: ?>
                            –
                        <?php endif; ?>
                    </td>
                    <td class="link-stack">
                        <a href="<?= e(LinkBuilder::object($c->osmType, $c->osmId)) ?>">OSM</a>
                        <a href="<?= e(LinkBuilder::history($c->osmType, $c->osmId)) ?>">Historie</a>
                        <?php if ($c->changesetId !== null): ?>
                            <a href="<?= e(LinkBuilder::osmcha($c->changesetId)) ?>">OSMCha</a>
                            <a href="<?= e(LinkBuilder::changeset($c->changesetId)) ?>">Changeset</a>
                        <?php endif; ?>
                        <?php if ($box !== null): ?>
                            <a href="<?= e(LinkBuilder::josmLoadAndZoom($box, $select)) ?>">JOSM</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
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
                <?php if ($action === 'ignore'): ?>
                    <label for="ignore_until">Ignorieren bis (Datum, UTC)</label>
                    <input type="date" id="ignore_until" name="ignore_until">
                <?php endif; ?>
                <div class="button-row"><button type="submit"><?= e(FindingStateMachine::actionLabel($action)) ?></button></div>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<section class="card section-gap">
    <h2>Historie</h2>
    <?php if ($events === []): ?>
        <p class="muted">Keine Ereignisse.</p>
    <?php else: ?>
        <ol class="plain-list history-list">
            <?php foreach ($events as $event): ?>
                <li>
                    <strong><?= e($fmt->dateTime($event->at)) ?></strong>
                    – <?= e($event->type) ?>
                    <?php if ($event->fromState !== null || $event->toState !== null): ?>
                        (<?= e($event->fromState ?? '–') ?> → <?= e($event->toState ?? '–') ?>)
                    <?php endif; ?>
                    <span class="muted"><?= e($event->actor) ?></span>
                    <?php if ($event->note !== ''): ?>
                        <div><?= e($event->note) ?></div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ol>
    <?php endif; ?>
</section>
