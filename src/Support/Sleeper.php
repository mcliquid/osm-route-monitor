<?php

declare(strict_types=1);

namespace App\Support;

interface Sleeper
{
    public function sleep(float $seconds): void;
}
