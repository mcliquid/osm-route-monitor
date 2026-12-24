<?php

declare(strict_types=1);

namespace App\Net;

use DateTimeImmutable;
use RuntimeException;

/**
 * No requests to this provider before $until: either the circuit breaker is open or a 429 backoff is active.
 */
final class CircuitOpen extends RuntimeException
{
    /** @param 'circuit'|'backoff'|'blocked_403' $reason */
    public function __construct(
        public readonly string $provider,
        public readonly DateTimeImmutable $until,
        public readonly string $reason,
    ) {
        parent::__construct('Requests to ' . $provider . ' are suspended (' . $reason . ').');
    }
}
