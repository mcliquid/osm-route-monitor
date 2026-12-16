<?php

declare(strict_types=1);

/**
 * @var string|null $error
 * @var array<string,string> $values
 * @var list<string> $profiles
 * @var int $intervalMin
 * @var int $intervalMax
 * @var string $maxMegabytes
 * @var string $csrfToken
 */
?>
<section class="card card-form">
    <h1>Neue Route</h1>
    <?php if ($error !== null): ?>
        <p class="alert alert-error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>
    <form method="post" action="/routes" enctype="multipart/form-data" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

        <label for="name">Name</label>
        <input type="text" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="120" required>

        <label for="description">Beschreibung (optional)</label>
        <textarea id="description" name="description" rows="3" maxlength="2000"><?= e($values['description']) ?></textarea>

        <label for="gpx">GPX-Datei (maximal <?= e($maxMegabytes) ?> MB)</label>
        <input type="file" id="gpx" name="gpx" accept=".gpx,application/gpx+xml,application/xml,text/xml" required>

        <label for="profile">Routing-Profil</label>
        <select id="profile" name="profile">
            <?php foreach ($profiles as $profile): ?>
                <option value="<?= e($profile) ?>"<?= e($profile === $values['profile'] ? ' selected' : '') ?>><?= e($profile) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="interval_days">Prüfintervall in Tagen (<?= e($intervalMin) ?>–<?= e($intervalMax) ?>)</label>
        <input type="number" id="interval_days" name="interval_days" value="<?= e($values['interval_days']) ?>" min="<?= e($intervalMin) ?>" max="<?= e($intervalMax) ?>" required>

        <p class="muted">Die Datei wird unverändert gespeichert. Das Profil lässt sich später nur über „Neue Referenz erstellen“ ändern.</p>
        <div class="button-row">
            <button type="submit">Hochladen</button>
            <a href="/">Abbrechen</a>
        </div>
    </form>
</section>
