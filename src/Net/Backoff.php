<?php

declare(strict_types=1);

namespace App\Net;

use App\Support\Random;

/**
 * Exponential backoff with jitter (SPECIFICATION section 10.2):
 * min(base x 2^(n-1), max) x random factor in [0.8, 1.2], n counting from 1.
 */
final class Backoff
{
    public function __construct(
        private readonly int $baseS,
        private readonly int $maxS,
        private readonly Random $random,
    ) {
    }

    /** @return positive-int seconds */
    public function delaySeconds(int $attempt): int
    {
        $attempt = max(1, $attempt);
        $exponent = min($attempt - 1, 30); // keeps the multiplication far from integer overflow
        $nominal = min($this->baseS * (2 ** $exponent), $this->maxS);
        $factor = $this->random->int(800, 1200) / 1000;

        return max(1, (int) round($nominal * $factor));
    }
}
