<?php

declare(strict_types=1);

namespace App\Net;

use DateTimeImmutable;
use RuntimeException;

/**
 * The own daily request limit for a provider is used up (SPECIFICATION section 10.1, LIMIT_REACHED).
 * Note: ARCHITECTURE section 6.2 calls this LimitExceeded; AGENTS.md names it LimitReached.
 */
final class LimitReached extends RuntimeException
{
    public function __construct(
        public readonly string $usageKey,
        public readonly int $limit,
        public readonly DateTimeImmutable $retryAt,
    ) {
        parent::__construct('Daily request limit reached for ' . $usageKey . ' (' . $limit . ').');
    }
}
