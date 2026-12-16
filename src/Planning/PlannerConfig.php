<?php

declare(strict_types=1);

namespace App\Planning;

use App\App\Config;

/**
 * Parameters of the waypoint planner (config groups "planner" and the GPX-divergence part of "compare").
 * The defaults equal config/config.example.php.
 */
final class PlannerConfig
{
    public function __construct(
        public readonly float $waypointSpacingM = 5000.0,
        public readonly float $minSpacingM = 1500.0,
        public readonly float $refineMinSpacingM = 300.0,
        public readonly float $searchWindowM = 1000.0,
        public readonly float $selfProximityM = 40.0,
        public readonly float $selfProximityMinAlongM = 300.0,
        public readonly float $turnWindowM = 50.0,
        public readonly float $turnMaxDeg = 35.0,
        public readonly float $unsafeBufferM = 100.0,
        public readonly int $maxRefineIterations = 2,
        public readonly int $maxInsertedPerIteration = 20,
        public readonly float $resampleStepM = 10.0,
        public readonly float $gpxEnterThresholdM = 30.0,
        public readonly float $exitThresholdM = 12.0,
        public readonly float $gpxMinStretchM = 150.0,
        public readonly float $searchRadiusM = 60.0,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->float('planner.waypoint_spacing_m'),
            $config->float('planner.min_spacing_m'),
            $config->float('planner.refine_min_spacing_m'),
            $config->float('planner.search_window_m'),
            $config->float('planner.self_proximity_m'),
            $config->float('planner.self_proximity_min_along_m'),
            $config->float('planner.turn_window_m'),
            $config->float('planner.turn_max_deg'),
            $config->float('planner.unsafe_buffer_m'),
            $config->int('planner.max_refine_iterations'),
            $config->int('planner.max_inserted_per_iteration'),
            $config->float('compare.resample_step_m'),
            $config->float('compare.gpx_enter_threshold_m'),
            $config->float('compare.exit_threshold_m'),
            $config->float('compare.gpx_min_stretch_m'),
            $config->float('compare.search_radius_m'),
        );
    }
}
