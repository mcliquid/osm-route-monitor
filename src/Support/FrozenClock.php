<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Test clock that only moves when told to.
 */
final class FrozenClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string|DateTimeImmutable $now = '2027-01-15T12:00:00Z')
    {
        $this->now = $now instanceof DateTimeImmutable
            ? $now->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string|DateTimeImmutable $now): void
    {
        $this->now = (new self($now))->now;
    }

    /** @param string $modifier e.g. "+8 hours" */
    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
