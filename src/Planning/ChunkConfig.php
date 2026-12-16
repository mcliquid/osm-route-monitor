<?php

declare(strict_types=1);

namespace App\Planning;

use App\App\Config;

final class ChunkConfig
{
    public function __construct(
        public readonly float $maxLengthM = 50000.0,
        public readonly int $maxPoints = 15,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->float('chunk.max_length_m'), $config->int('brouter.max_points_per_request'));
    }
}
