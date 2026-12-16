<?php

declare(strict_types=1);

namespace App\Support;

final class NativeSleeper implements Sleeper
{
    public function sleep(float $seconds): void
    {
        if ($seconds > 0.0) {
            usleep((int) round($seconds * 1000000));
        }
    }
}
