<?php

declare(strict_types=1);

namespace App\Support;

interface Random
{
    /** @param positive-int $length */
    public function bytes(int $length): string;

    /** Uniform-ish integer in [$min, $max]. */
    public function int(int $min, int $max): int;
}
