<?php

declare(strict_types=1);

namespace App\Net;

use App\Repository\ApiUsageRepository;
use App\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Own daily request budget per usage key (api_usage, day = UTC date).
 * Attempts are counted before the request is sent, so that a PHP abort mid-request cannot grant extra requests.
 */
final class UsageLimiter
{
    private const HARD_CAP = [
        'overpass' => 5,
        'osm_api' => 20,
    ];

    /** @param array<string,int> $limits requests per UTC day per usage key */
    public function __construct(
        private readonly ApiUsageRepository $usage,
        private readonly Clock $clock,
        private readonly array $limits,
    ) {
    }

    /** @throws LimitReached */
    public function assertAllowed(string $usageKey): void
    {
        $limit = $this->limit($usageKey);
        if ($this->used($usageKey) >= $limit) {
            throw new LimitReached($usageKey, $limit, $this->nextWindowStart());
        }
    }

    public function recordAttempt(string $usageKey): void
    {
        $this->usage->add($this->today(), $usageKey, 1, 0, 0);
    }

    public function recordResult(string $usageKey, int $bytes, bool $error): void
    {
        $this->usage->add($this->today(), $usageKey, 0, $bytes, $error ? 1 : 0);
    }

    public function used(string $usageKey): int
    {
        return $this->usage->requests($this->today(), $usageKey);
    }

    public function limit(string $usageKey): int
    {
        if (!array_key_exists($usageKey, $this->limits)) {
            throw new \InvalidArgumentException('Unknown usage key: ' . $usageKey);
        }

        $limit = $this->limits[$usageKey];
        if (array_key_exists($usageKey, self::HARD_CAP)) {
            $limit = min($limit, self::HARD_CAP[$usageKey]);
        }

        return $limit;
    }

    /** Next day 00:05 UTC: when a paused run may continue (SPECIFICATION section 10.1). */
    public function nextWindowStart(): DateTimeImmutable
    {
        return $this->clock->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('tomorrow')
            ->setTime(0, 5);
    }

    private function today(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }
}
