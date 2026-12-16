<?php

declare(strict_types=1);

namespace App\Compare;

use App\App\Config;

/**
 * Parameters of the route comparison (config group "compare" plus attribution.bbox_buffer_m).
 * The defaults equal config/config.example.php.
 */
final class CompareConfig
{
    public function __construct(
        public readonly float $resampleStepM = 10.0,
        public readonly float $enterThresholdM = 25.0,
        public readonly float $exitThresholdM = 12.0,
        public readonly float $matchRadiusM = 15.0,
        public readonly float $searchRadiusM = 60.0,
        public readonly float $backtrackToleranceM = 50.0,
        public readonly float $mergeGapM = 50.0,
        public readonly float $minStretchM = 50.0,
        public readonly float $shiftMaxDistanceM = 60.0,
        public readonly float $shiftMaxDeltaRatio = 0.05,
        public readonly float $majorDeltaM = 500.0,
        public readonly float $majorRefLengthM = 1000.0,
        public readonly float $waypointShiftM = 15.0,
        public readonly float $bboxBufferM = 100.0,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->float('compare.resample_step_m'),
            $config->float('compare.enter_threshold_m'),
            $config->float('compare.exit_threshold_m'),
            $config->float('compare.match_radius_m'),
            $config->float('compare.search_radius_m'),
            $config->float('compare.backtrack_tolerance_m'),
            $config->float('compare.merge_gap_m'),
            $config->float('compare.min_stretch_m'),
            $config->float('compare.shift_max_distance_m'),
            $config->float('compare.shift_max_delta_ratio'),
            $config->float('compare.major_delta_m'),
            $config->float('compare.major_ref_length_m'),
            $config->float('compare.waypoint_shift_m'),
            $config->float('attribution.bbox_buffer_m'),
        );
    }
}
