<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/bootstrap.php';

// Automated tests never talk to the network (TEST_PLAN section 1). Any http(s)/ftp stream access throws.
\App\Tests\Support\NetworkGuard::install();
