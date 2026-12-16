<?php

declare(strict_types=1);

/**
 * @var list<array{finding:\App\Repository\FindingRecord,route_name:string}> $items
 * @var ?string $filter
 * @var \App\Support\Format $fmt
 */

$filters = [
    '' => 'Offen / in Bearbeitung',
    'open' => 'offen',
    'accepted' => 'akzeptiert',
    'ignored' => 'ignoriert',
    'osm_error' => 'OSM-Fehler',
    'resolved' => 'behoben',
    'superseded' => 'abgelöst',
];
?>
<section class="card">
    <div class="card-head">
        <h1>Meldungen</h1>
    </div>
    <form method="get" action="/findings" class="form filter-form">
        <label for="state">Zustand</label>
        <select id="state" name="state">
            <?php foreach ($filters as $value => $label): ?>
                <option value="<?= e($value) ?>"<?php if (($filter ?? '') === $value): ?> selected<?php endif; ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <div class="button-row"><button type="submit">Filtern</button></div>
    </form>

    <?php if ($items === []): ?>
        <p class="muted">Keine Meldungen für diesen Filter.</p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr>
                <th>Titel</th>
                <th>Route</th>
                <th>Zustand</th>
                <th>Schwere</th>
                <th>Bereich</th>
                <th>Aktualisiert</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <?php $f = $item['finding']; ?>
                <tr>
                    <td><a href="/findings/<?= e($f->id) ?>"><?= e($f->title) ?></a></td>
                    <td><a href="/routes/<?= e($f->routeId) ?>"><?= e($item['route_name']) ?></a></td>
                    <td><?= e($fmt->findingState($f->state)) ?></td>
                    <td><?= e($fmt->findingSeverity($f->severity)) ?></td>
                    <td><?= e($fmt->km($f->refFromM)) ?>–<?= e($fmt->km($f->refToM)) ?></td>
                    <td><?= e($fmt->dateTime($f->updatedAt)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
