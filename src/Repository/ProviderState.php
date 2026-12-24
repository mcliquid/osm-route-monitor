<?php

declare(strict_types=1);

namespace App\Repository;

use DateTimeImmutable;

final class ProviderState
{
    public function __construct(
        public readonly string $provider,
        public readonly int $consecutiveFailures = 0,
        public readonly ?DateTimeImmutable $backoffUntil = null,
        public readonly ?DateTimeImmutable $circuitOpenUntil = null,
        public readonly ?DateTimeImmutable $lastRequestAt = null,
        public readonly int $lastRequestSubsec = 0,
        public readonly ?DateTimeImmutable $lastRequestFinishedAt = null,
        public readonly int $lastRequestFinishedSubsec = 0,
        public readonly bool $manualBlock = false,
        public readonly ?string $lastError = null,
    ) {
    }
}
