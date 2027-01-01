<?php

declare(strict_types=1);

/**
 * @var list<array{route:\App\Repository\RouteRecord,last:?\App\Repository\RunRecord,open:array{major:int,minor:int}}> $rows
 * @var array<string,\App\Repository\ProviderState> $providers
 * @var array<string,array{used:int,limit:int}> $usage
 * @var ?string $lastCron
 * @var int $suppressedMails
 * @var string $csrfToken
 * @var \App\Support\Format $fmt
 * @var \App\Support\Clock|null $clock unused
 */

$cronStale = false;
if ($lastCron !== null && $lastCron !== '') {
    $cronStale = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp()
        - \App\Support\Time::parse($lastCron)->getTimestamp() > 3600;
}
?>
<section class="card">
    <div class="card-head">
        <h1>Übersicht</h1>
        <a class="button" href="/routes/new">Neue Route</a>
    </div>

    <div class="dashboard-meta">
        <h2>Provider-Status</h2>
        <ul class="plain-list">
            <?php foreach ($providers as $name => $state): ?>
                <li>
                    <strong><?= e($name) ?></strong>:
                    <?php if ($state->manualBlock): ?>
                        Manuell gesperrt (HTTP 403) – Freigabe in der Übersicht erforderlich
                    <?php elseif ($state->circuitOpenUntil !== null): ?>
                        Circuit offen bis <?= e($fmt->dateTime(\App\Support\Time::iso($state->circuitOpenUntil))) ?>
                    <?php elseif ($state->backoffUntil !== null): ?>
                        Backoff bis <?= e($fmt->dateTime(\App\Support\Time::iso($state->backoffUntil))) ?>
                    <?php else: ?>
                        ok
                    <?php endif; ?>
                    <?php if (isset($usage[$name])): ?>
                        – Verbrauch <?= e($usage[$name]['used']) ?>/<?= e($usage[$name]['limit']) ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php foreach ($usage as $key => $row): ?>
                <?php if (!isset($providers[$key])): ?>
                    <li><strong><?= e($key) ?></strong>: <?= e($row['used']) ?>/<?= e($row['limit']) ?> Anfragen heute</li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
        <?php
        $brouter = $providers['brouter'] ?? null;
        $circuitOpen = $brouter !== null && $brouter->circuitOpenUntil !== null;
        ?>
        <?php foreach (\App\Net\NetPolicy::PROVIDERS as $providerName): ?>
            <?php
            $state = $providers[$providerName] ?? null;
            if ($state === null || (!$state->manualBlock && $state->circuitOpenUntil === null)) {
                continue;
            }
            ?>
            <form method="post" action="/provider/release" class="inline-form section-gap">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="provider" value="<?= e($providerName) ?>">
                <p class="alert alert-warning">
                    <?= e($providerName) ?> ist gesperrt<?php if ($state->circuitOpenUntil !== null): ?>
                        (Circuit offen bis <?= e($fmt->dateTime(\App\Support\Time::iso($state->circuitOpenUntil))) ?>)<?php endif; ?>.
                </p>
                <button type="submit" class="button"><?= e($providerName) ?> manuell freigeben</button>
            </form>
        <?php endforeach; ?>
        <p class="<?= e($cronStale ? 'alert alert-warning' : 'muted') ?>">
            Letzter Cron-Lauf: <?= e($fmt->dateTime($lastCron)) ?>
            <?php if ($cronStale): ?> (älter als 1 Stunde)<?php endif; ?>
        </p>
        <?php if ($suppressedMails > 0): ?>
            <p class="alert alert-warning"><?= e($suppressedMails) ?> Mail(s) wegen Tageslimit unterdrückt.</p>
        <?php endif; ?>
    </div>

    <?php if ($rows === []): ?>
        <p class="muted">Noch keine Routen angelegt.</p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr>
                <th>Name</th>
                <th>Status</th>
                <th>Länge</th>
                <th>Rundkurs</th>
                <th>Letzte Prüfung</th>
                <th>Nächster Termin</th>
                <th>Offene Meldungen</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $route = $row['route']; $last = $row['last']; $open = $row['open']; ?>
                <tr>
                    <td><a href="/routes/<?= e($route->id) ?>"><?= e($route->name) ?></a></td>
                    <td><?= e($fmt->status($route->status)) ?></td>
                    <td><?= e($fmt->km($route->gpxLengthM)) ?></td>
                    <td><?= e($fmt->yesNo($route->isLoop)) ?></td>
                    <td>
                        <?= e($fmt->dateTime($route->lastOkAt)) ?>
                        <?php if ($last !== null): ?>
                            <span class="muted">(<?= e($fmt->runStatus($last->status)) ?><?php if ($last->outcome !== null): ?>, <?= e($fmt->runOutcome($last->outcome)) ?><?php endif; ?>)</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($fmt->dateTime($route->nextCheckAt)) ?></td>
                    <td>
                        <?php if ($open['major'] + $open['minor'] === 0): ?>
                            –
                        <?php else: ?>
                            <a href="/findings?state=open"><?= e($open['major']) ?> wesentlich / <?= e($open['minor']) ?> gering</a>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($route->status === 'active'): ?>
                            <form method="post" action="/routes/<?= e($route->id) ?>/check" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button type="submit" class="link-button">Jetzt prüfen</button>
                            </form>
                        <?php elseif (in_array($route->status, ['draft', 'setup_failed', 'awaiting_confirmation', 'setup_running'], true)): ?>
                            <a href="/routes/<?= e($route->id) ?>/setup">Einrichtung</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
