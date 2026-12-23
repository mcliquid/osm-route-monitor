<?php

declare(strict_types=1);

// Hosting smoke (offline checks): https://<host>/smoke.php?t=<cron.token>
// Network probes (BRouter): php tools/smoke_test.php on the server or locally
require __DIR__ . '/../src/bootstrap.php';

\App\App\Kernel::main(dirname(__DIR__), 'smoke');