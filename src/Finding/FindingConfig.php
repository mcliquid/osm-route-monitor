<?php

declare(strict_types=1);

namespace App\Finding;

use App\App\Config;

final class FindingConfig
{
    public function __construct(
        public readonly float $matchOverlapRatio = 0.5,
        public readonly float $matchPointDistanceM = 200.0,
        public readonly float $changeDeltaM = 200.0,
        public readonly float $changeDeltaRatio = 0.25,
        public readonly float $changeGeometryM = 50.0,
        public readonly int $reopenWindowDays = 60,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->float('findings.match_overlap_ratio'),
            $config->float('findings.match_point_distance_m'),
            $config->float('findings.change_delta_m'),
            $config->float('findings.change_delta_ratio'),
            $config->float('findings.change_geometry_m'),
            $config->int('findings.reopen_window_days'),
        );
    }
}
