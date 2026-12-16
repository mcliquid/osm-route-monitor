<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\FrozenClock;
use App\Support\Sleeper;

/**
 * Sleeping advances the frozen clock instead of blocking.
 */
final class FakeSleeper implements Sleeper
{
    /** @var list<float> */
    public array $sleeps = [];

    public function __construct(private readonly FrozenClock $clock)
    {
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->clock->advance('+' . (int) ceil($seconds) . ' seconds');
    }
}
