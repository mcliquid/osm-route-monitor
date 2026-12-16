<?php

declare(strict_types=1);

// Cron entry point: https://<host>/cron.php?t=<cron.token>. Wrong or missing token: 403 without body.
require __DIR__ . '/../src/bootstrap.php';

\App\App\Kernel::main(dirname(__DIR__), 'cron');
