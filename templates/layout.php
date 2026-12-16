<?php

declare(strict_types=1);

/**
 * @var string $title
 * @var string $content already rendered, trusted HTML of the inner template
 * @var bool $authenticated
 * @var string $csrfToken
 * @var string $appVersion
 * @var list<array{type: string, message: string}> $flash
 * @var list<string> $styles page specific stylesheets (local paths)
 * @var list<string> $scripts page specific scripts (local paths)
 */
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> – OSM Route Monitor</title>
    <link rel="stylesheet" href="/assets/css/app.css">
    <?php foreach ($styles as $style): ?>
        <link rel="stylesheet" href="<?= e($style) ?>">
    <?php endforeach; ?>
</head>
<body>
<header class="site-header">
    <a class="site-title" href="/">OSM Route Monitor</a>
    <?php if ($authenticated): ?>
        <nav class="site-nav" aria-label="Hauptnavigation">
            <a href="/">Übersicht</a>
            <a href="/findings">Meldungen</a>
            <a href="/routes/new">Neue Route</a>
            <a href="/export">Export</a>
            <form method="post" action="/logout" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <button type="submit" class="link-button">Abmelden</button>
            </form>
        </nav>
    <?php endif; ?>
</header>
<main class="site-main">
    <?php foreach ($flash as $message): ?>
        <?php $role = $message['type'] === 'error' ? 'alert' : 'status'; ?>
        <p class="alert alert-<?= e($message['type']) ?>" role="<?= e($role) ?>"><?= e($message['message']) ?></p>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<footer class="site-footer">
    <span>OSM Route Monitor <?= e($appVersion) ?></span>
    <span>Kartendaten © OpenStreetMap-Mitwirkende</span>
</footer>
<?php foreach ($scripts as $script): ?>
    <script src="<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>
