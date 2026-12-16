<?php

declare(strict_types=1);

namespace App\Gpx;

use App\App\Config;

/**
 * Upload limits (SPECIFICATION section 3, keys gpx.*).
 */
final class GpxLimits
{
    public function __construct(
        public readonly int $maxBytes = 15728640,
        public readonly int $maxPoints = 200000,
        public readonly float $maxLengthM = 1000000.0,
        public readonly float $loopToleranceM = 300.0,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->int('gpx.max_bytes'),
            $config->int('gpx.max_points'),
            $config->float('gpx.max_length_m'),
            $config->float('gpx.loop_tolerance_m'),
        );
    }
}
