<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/bootstrap.php';

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
        return true;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Automated tests never talk to the network (TEST_PLAN section 1). Any http(s)/ftp stream access throws.
\App\Tests\Support\NetworkGuard::install();
