<?php

declare(strict_types=1);

// RSS entry point: https://<host>/feed.php?t=<feed.token>. Wrong or missing token: 404.
require __DIR__ . '/../src/bootstrap.php';

\App\App\Kernel::main(dirname(__DIR__), 'feed');
