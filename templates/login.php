<?php

declare(strict_types=1);

/**
 * @var string|null $error
 * @var string $csrfToken
 */
?>
<section class="card card-narrow">
    <h1>Anmeldung</h1>
    <?php if ($error !== null): ?>
        <p class="alert alert-error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>
    <form method="post" action="/login" class="form">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <label for="password">Passwort</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required autofocus>
        <button type="submit">Anmelden</button>
    </form>
</section>
