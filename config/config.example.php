<?php

declare(strict_types=1);

/**
 * OSM Route Monitor - example configuration.
 *
 * Copy this file to config/config.php and fill in every key that is empty ('') below.
 * config.php only needs the keys you want to change: missing keys fall back to the defaults
 * in this file (SPECIFICATION section 3). Unknown keys and invalid values abort the start
 * with a descriptive error.
 *
 * Lengths are in metres, durations in seconds unless the key name says otherwise.
 * Never commit config/config.php.
 */

return [
    'app' => [
        // REQUIRED. Public base URL without trailing slash, e.g. https://orm.example.de
        'base_url' => '',
        // 'prod' or 'dev'. 'dev' allows http:// URLs and the 'fake' routing provider.
        'env' => 'prod',
        'timezone_display' => 'Europe/Berlin',
        // REQUIRED. Contact for the User-Agent of outgoing requests (https URL or mailto:).
        'contact_url' => '',
        // null = read from src/version.php
        'version' => null,
    ],

    'auth' => [
        // REQUIRED. Output of password_hash(); create it locally with: php tools/hash_password.php
        'password_hash' => '',
        'session_idle_s' => 28800,
        // Failed logins per 15 minutes and IP hash before the login is blocked.
        'login_max_failures' => 5,
        // REQUIRED. Random secret (>= 16 characters) used to hash IP addresses.
        'ip_hash_secret' => '',
    ],

    'cron' => [
        // REQUIRED. 64 hex characters: php -r "echo bin2hex(random_bytes(32));"
        'token' => '',
        'time_budget_s' => 20,
        'lease_s' => 90,
        // Local time window in which scheduled runs are started.
        'scheduled_window' => '01:00-08:00',
    ],

    'feed' => [
        // REQUIRED. Read-only token for feed.php, must differ from cron.token.
        'token' => '',
    ],

    'paths' => [
        'data_dir' => __DIR__ . '/../data',
    ],

    'gpx' => [
        'max_bytes' => 15728640,
        'max_points' => 200000,
        'max_length_m' => 1000000,
        'loop_tolerance_m' => 300,
    ],

    'routing' => [
        // 'brouter'; 'fake' is only allowed with app.env = 'dev'.
        'provider' => 'brouter',
        'profile_default' => 'fastbike',
    ],

    'brouter' => [
        'base_url' => 'https://brouter.de',
        // null disables the data-version check.
        'segments_url' => 'https://brouter.de/brouter/segments4',
        // null disables the profile hash.
        'profiles_url' => 'https://brouter.de/brouter/profiles2',
        'snapshot_lag_hours' => 48,
        'timeout_s' => 45,
        'max_points_per_request' => 15,
    ],

    'planner' => [
        'waypoint_spacing_m' => 5000,
        'min_spacing_m' => 1500,
        'refine_min_spacing_m' => 300,
        'search_window_m' => 1000,
        'self_proximity_m' => 40,
        'self_proximity_min_along_m' => 300,
        'turn_window_m' => 50,
        'turn_max_deg' => 35,
        'unsafe_buffer_m' => 100,
        'max_refine_iterations' => 2,
        'max_inserted_per_iteration' => 20,
    ],

    'chunk' => [
        'max_length_m' => 50000,
    ],

    'compare' => [
        'resample_step_m' => 10,
        'enter_threshold_m' => 25,
        'exit_threshold_m' => 12,
        'match_radius_m' => 15,
        'search_radius_m' => 60,
        'backtrack_tolerance_m' => 50,
        'merge_gap_m' => 50,
        'min_stretch_m' => 50,
        'gpx_enter_threshold_m' => 30,
        'gpx_min_stretch_m' => 150,
        'shift_max_distance_m' => 60,
        'shift_max_delta_ratio' => 0.05,
        'major_delta_m' => 500,
        'major_ref_length_m' => 1000,
        'waypoint_shift_m' => 15,
    ],

    'findings' => [
        'match_overlap_ratio' => 0.5,
        'match_point_distance_m' => 200,
        'change_delta_m' => 200,
        'change_delta_ratio' => 0.25,
        'change_geometry_m' => 50,
        'reopen_window_days' => 60,
    ],

    'schedule' => [
        'interval_days_default' => 7,
        'jitter_max_minutes' => 120,
        // Route at the latest after this many days even if the data version is unchanged.
        'force_full_check_days' => 28,
        // Delays in hours after consecutive technical failures.
        'technical_retry_hours' => [6, 24],
    ],

    'manual' => [
        'per_route_per_day' => 2,
        'global_per_day' => 10,
        'min_gap_minutes' => 30,
    ],

    'limits' => [
        'brouter_per_day' => 150,
        'brouter_probe_per_day' => 50,
        'overpass_per_day' => 20,
        'osm_api_per_day' => 20,
        'mail_per_day' => 10,
    ],

    'net' => [
        // Minimum pause between two requests to the same provider.
        'pause_s' => [
            'brouter' => 5,
            'overpass' => 10,
            'osm_api' => 2,
        ],
        'max_attempts' => 3,
        'backoff_base_s' => 60,
        'backoff_max_s' => 21600,
        'retry_after_cap_s' => 86400,
        'circuit_failures' => 5,
        'circuit_open_s' => 3600,
    ],

    'overpass' => [
        'url' => 'https://overpass-api.de/api/interpreter',
        'timeout_s' => 60,
        'maxsize' => 67108864,
    ],

    'attribution' => [
        'enabled' => true,
        'bbox_buffer_m' => 100,
        'max_bbox_deg2' => 0.05,
        't1_margin_hours' => 72,
        't2_margin_hours' => 24,
        'max_candidates' => 20,
        'max_changesets' => 5,
        'wait_hours' => 2,
        'for_geometry_shift' => false,
    ],

    'osm_api' => [
        'enabled' => true,
        'base_url' => 'https://api.openstreetmap.org',
    ],

    'mail' => [
        'enabled' => true,
        // REQUIRED while mail.enabled is true: recipient address.
        'to' => '',
        // REQUIRED while mail.enabled is true: sender, a mailbox on your own domain.
        'from' => '',
        'notify_minor' => false,
        'notify_geometry_shift' => false,
        'notify_resolved' => true,
    ],

    'retention' => [
        'run_geometry_days' => 90,
    ],

    'backup' => [
        'keep_daily' => 14,
        'keep_weekly' => 8,
        'hour_local' => 3,
    ],
];
