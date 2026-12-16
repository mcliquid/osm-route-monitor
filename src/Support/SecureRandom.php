<?php

declare(strict_types=1);

namespace App\Support;

final class SecureRandom implements Random
{
    public function bytes(int $length): string
    {
        return random_bytes($length);
    }

    public function int(int $min, int $max): int
    {
        return random_int($min, $max);
    }
}
