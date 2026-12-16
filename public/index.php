<?php

declare(strict_types=1);

// Front controller for the UI and JSON endpoints.
require __DIR__ . '/../src/bootstrap.php';

\App\App\Kernel::main(dirname(__DIR__), 'web');
