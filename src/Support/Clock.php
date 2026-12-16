<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

interface Clock
{
    /** Current instant, always in UTC. */
    public function now(): DateTimeImmutable;
}
