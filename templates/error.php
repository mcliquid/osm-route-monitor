<?php

declare(strict_types=1);

/**
 * @var int $status
 * @var string $title
 * @var string $message
 */
?>
<section class="card card-narrow">
    <h1><?= e($title) ?></h1>
    <p class="alert alert-error" role="alert"><?= e($message) ?></p>
    <p><a href="/">Zur Übersicht</a></p>
</section>
