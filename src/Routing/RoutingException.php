<?php

declare(strict_types=1);

namespace App\Routing;

use RuntimeException;

final class RoutingException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ErrorClass $class,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }
}
