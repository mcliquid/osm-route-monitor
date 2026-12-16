<?php

declare(strict_types=1);

namespace App\Job;

use App\Support\Clock;
use DateTimeImmutable;

/**
 * Time budget of one slice (SPECIFICATION section 9).
 */
final class Budget
{
    /** A BRouter or Overpass request is only started with at least this much budget left. */
    public const MIN_FOR_REQUEST_S = 12.0;

    public function __construct(private readonly Clock $clock, public readonly DateTimeImmutable $deadline)
    {
    }

    public function leftS(): float
    {
        return (float) $this->deadline->format('U.u') - (float) $this->clock->now()->format('U.u');
    }

    public function allowsRequest(): bool
    {
        return $this->leftS() >= self::MIN_FOR_REQUEST_S;
    }
}
