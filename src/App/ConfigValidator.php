<?php

declare(strict_types=1);

namespace App\App;

/**
 * Validates a merged configuration array against the defaults (SPECIFICATION section 3).
 * Collects all problems so that an administrator can fix them in one pass.
 */
final class ConfigValidator
{
    /** @var array<string,array{int,int}> inclusive [min, max]; integers without an entry must be >= 0 */
    private const INT_RANGES = [
        'auth.session_idle_s' => [60, 2592000],
        'auth.login_max_failures' => [1, 100],
        'cron.time_budget_s' => [5, 55],
        'cron.lease_s' => [30, 3600],
        'gpx.max_bytes' => [1024, 104857600],
        'gpx.max_points' => [2, 2000000],
        'gpx.max_length_m' => [1000, 5000000],
        'gpx.loop_tolerance_m' => [0, 5000],
        'brouter.snapshot_lag_hours' => [0, 720],
        'brouter.timeout_s' => [1, 300],
        'brouter.max_points_per_request' => [2, 200],
        'planner.waypoint_spacing_m' => [500, 50000],
        'planner.min_spacing_m' => [100, 50000],
        'chunk.max_length_m' => [1000, 200000],
        'compare.resample_step_m' => [1, 100],
        'findings.reopen_window_days' => [0, 3650],
        'schedule.interval_days_default' => [2, 60],
        'schedule.jitter_max_minutes' => [0, 1440],
        'schedule.force_full_check_days' => [1, 365],
        'net.max_attempts' => [1, 10],
        'net.backoff_base_s' => [1, 86400],
        'net.backoff_max_s' => [1, 604800],
        'net.circuit_failures' => [1, 100],
        'net.circuit_open_s' => [60, 86400],
        'overpass.timeout_s' => [5, 300],
        'retention.run_geometry_days' => [7, 3650],
        'backup.keep_daily' => [1, 365],
        'backup.keep_weekly' => [0, 520],
        'backup.hour_local' => [0, 23],
    ];

    /** @var array<string,array{float,float}> inclusive [min, max]; floats without an entry must be >= 0 */
    private const FLOAT_RANGES = [
        'compare.shift_max_delta_ratio' => [0.0, 1.0],
        'findings.match_overlap_ratio' => [0.01, 1.0],
        'findings.change_delta_ratio' => [0.0, 1.0],
    ];

    /** @var list<string> keys with a string default that may also be set to null (feature switched off) */
    private const NULLABLE_STRINGS = ['brouter.segments_url', 'brouter.profiles_url'];

    /** @var list<string> */
    private const REQUIRED_STRINGS = [
        'app.base_url',
        'app.contact_url',
        'auth.password_hash',
        'auth.ip_hash_secret',
        'cron.token',
        'feed.token',
    ];

    /**
     * @param array<string,mixed> $defaults
     * @param array<string,mixed> $values merged configuration
     * @return list<string> human-readable problems (German), empty if valid
     */
    public static function validate(array $defaults, array $values): array
    {
        $errors = [];
        self::walk($defaults, $values, '', $errors);
        if ($errors === []) {
            self::semantic($values, $errors);
        }

        return $errors;
    }

    /**
     * @param array<string,mixed> $defaults
     * @param array<string,mixed> $values
     * @param list<string> $errors
     */
    private static function walk(array $defaults, array $values, string $prefix, array &$errors): void
    {
        foreach (array_keys($values) as $key) {
            if (!array_key_exists($key, $defaults)) {
                $errors[] = "Unbekannter Konfigurationsschlüssel '{$prefix}{$key}' (Tippfehler?).";
            }
        }

        foreach ($defaults as $key => $default) {
            $path = $prefix . $key;
            $value = $values[$key] ?? null;

            if (is_array($default) && !array_is_list($default)) {
                if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                    $errors[] = "Schlüssel '{$path}' muss eine Gruppe (Array mit Schlüsseln) sein.";
                    continue;
                }
                /** @var array<string,mixed> $default */
                /** @var array<string,mixed> $value */
                self::walk($default, $value, $path . '.', $errors);
                continue;
            }

            if ($value === null && is_string($default) && in_array($path, self::NULLABLE_STRINGS, true)) {
                continue;
            }
            if (!self::typeMatches($default, $value)) {
                $errors[] = "Schlüssel '{$path}' hat den falschen Typ (erwartet: " . self::typeName($default) . ').';
            }
        }
    }

    private static function typeMatches(mixed $default, mixed $value): bool
    {
        return match (true) {
            $default === null => $value === null || is_string($value),
            is_bool($default) => is_bool($value),
            is_int($default) => is_int($value),
            is_float($default) => is_int($value) || is_float($value),
            is_string($default) => is_string($value),
            is_array($default) => is_array($value) && array_is_list($value),
            default => false,
        };
    }

    private static function typeName(mixed $default): string
    {
        return match (true) {
            $default === null => 'Text oder null',
            is_bool($default) => 'true/false',
            is_int($default) => 'ganze Zahl',
            is_float($default) => 'Zahl',
            is_string($default) => 'Text',
            default => 'Liste',
        };
    }

    /**
     * @param array<string,mixed> $values
     * @param list<string> $errors
     */
    private static function semantic(array $values, array &$errors): void
    {
        $get = static function (string $path) use ($values): mixed {
            $node = $values;
            foreach (explode('.', $path) as $part) {
                if (!is_array($node) || !array_key_exists($part, $node)) {
                    return null;
                }
                $node = $node[$part];
            }

            return $node;
        };

        $env = $get('app.env');
        if ($env !== 'prod' && $env !== 'dev') {
            $errors[] = "'app.env' muss 'prod' oder 'dev' sein.";
        }
        $dev = $env === 'dev';

        foreach (self::REQUIRED_STRINGS as $path) {
            $value = $get($path);
            if (!is_string($value) || trim($value) === '') {
                $errors[] = "Pflichtschlüssel '{$path}' fehlt oder ist leer.";
            }
        }
        if ($get('mail.enabled') === true) {
            foreach (['mail.to', 'mail.from'] as $path) {
                $value = $get($path);
                if (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $errors[] = "'{$path}' muss eine gültige E-Mail-Adresse sein (solange mail.enabled = true).";
                }
            }
        }

        $baseUrl = $get('app.base_url');
        if (is_string($baseUrl) && $baseUrl !== '' && !self::isHttpUrl($baseUrl, $dev)) {
            $errors[] = "'app.base_url' muss eine https-URL sein" . ($dev ? ' (in dev auch http)' : '') . '.';
        }
        $contact = $get('app.contact_url');
        if (is_string($contact) && $contact !== '') {
            $isMail = str_starts_with($contact, 'mailto:')
                && filter_var(substr($contact, 7), FILTER_VALIDATE_EMAIL) !== false;
            if (!$isMail && !self::isHttpUrl($contact, $dev)) {
                $errors[] = "'app.contact_url' muss eine URL oder mailto:-Adresse sein.";
            }
        }

        $hash = $get('auth.password_hash');
        if (is_string($hash) && $hash !== '' && password_get_info($hash)['algo'] === null) {
            $errors[] = "'auth.password_hash' ist kein gültiger password_hash()-Wert (tools/hash_password.php verwenden).";
        }
        $secret = $get('auth.ip_hash_secret');
        if (is_string($secret) && $secret !== '' && strlen($secret) < 16) {
            $errors[] = "'auth.ip_hash_secret' muss mindestens 16 Zeichen lang sein.";
        }

        foreach (['cron.token', 'feed.token'] as $path) {
            $token = $get($path);
            if (is_string($token) && $token !== '' && preg_match('/^[0-9a-fA-F]{32,}$/', $token) !== 1) {
                $errors[] = "'{$path}' muss aus mindestens 32 Hex-Zeichen bestehen (php -r \"echo bin2hex(random_bytes(32));\").";
            }
        }
        if ($get('cron.token') !== '' && $get('cron.token') === $get('feed.token')) {
            $errors[] = "'cron.token' und 'feed.token' müssen verschieden sein.";
        }

        $provider = $get('routing.provider');
        if ($provider !== 'brouter' && $provider !== 'fake') {
            $errors[] = "'routing.provider' muss 'brouter' oder 'fake' sein.";
        } elseif ($provider === 'fake' && !$dev) {
            $errors[] = "'routing.provider' = 'fake' ist nur mit app.env = 'dev' erlaubt.";
        }

        $zone = $get('app.timezone_display');
        if (!is_string($zone) || !in_array($zone, timezone_identifiers_list(), true)) {
            $errors[] = "'app.timezone_display' ist keine gültige Zeitzone.";
        }

        $window = $get('cron.scheduled_window');
        if (!is_string($window) || preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $window) !== 1) {
            $errors[] = "'cron.scheduled_window' muss das Format HH:MM-HH:MM haben.";
        }

        foreach (['brouter.base_url', 'overpass.url', 'osm_api.base_url'] as $path) {
            $url = $get($path);
            if (!is_string($url) || !self::isHttpUrl($url, $dev)) {
                $errors[] = "'{$path}' muss eine https-URL sein" . ($dev ? ' (in dev auch http)' : '') . '.';
            }
        }
        foreach (['brouter.segments_url', 'brouter.profiles_url'] as $path) {
            $url = $get($path);
            if ($url !== null && (!is_string($url) || !self::isHttpUrl($url, $dev))) {
                $errors[] = "'{$path}' muss eine https-URL oder null sein.";
            }
        }

        $profile = $get('routing.profile_default');
        if (!is_string($profile) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $profile) !== 1) {
            $errors[] = "'routing.profile_default' enthält ungültige Zeichen.";
        }

        $retry = $get('schedule.technical_retry_hours');
        if (!is_array($retry) || $retry === []) {
            $errors[] = "'schedule.technical_retry_hours' muss eine nicht leere Liste sein.";
        } else {
            foreach ($retry as $hours) {
                if (!is_int($hours) || $hours < 1 || $hours > 720) {
                    $errors[] = "'schedule.technical_retry_hours' darf nur ganze Zahlen von 1 bis 720 enthalten.";
                    break;
                }
            }
        }

        self::checkNumbers($values, '', $errors);
        self::checkRelations($get, $errors);
    }

    /**
     * @param array<string,mixed> $node
     * @param list<string> $errors
     */
    private static function checkNumbers(array $node, string $prefix, array &$errors): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value) && !array_is_list($value)) {
                /** @var array<string,mixed> $value */
                self::checkNumbers($value, $path . '.', $errors);
            } elseif (is_int($value)) {
                [$min, $max] = self::INT_RANGES[$path] ?? [0, PHP_INT_MAX];
                if ($value < $min || $value > $max) {
                    $errors[] = $max === PHP_INT_MAX
                        ? "'{$path}' muss mindestens {$min} sein."
                        : "'{$path}' muss zwischen {$min} und {$max} liegen.";
                }
            } elseif (is_float($value)) {
                [$min, $max] = self::FLOAT_RANGES[$path] ?? [0.0, INF];
                if ($value < $min || $value > $max) {
                    $errors[] = $max === INF
                        ? "'{$path}' muss mindestens {$min} sein."
                        : "'{$path}' muss zwischen {$min} und {$max} liegen.";
                }
            }
        }
    }

    /**
     * @param callable(string): mixed $get
     * @param list<string> $errors
     */
    private static function checkRelations(callable $get, array &$errors): void
    {
        $num = static function (string $path) use ($get): float {
            $v = $get($path);

            return is_int($v) || is_float($v) ? (float) $v : 0.0;
        };

        if ($num('cron.lease_s') <= $num('cron.time_budget_s')) {
            $errors[] = "'cron.lease_s' muss größer als 'cron.time_budget_s' sein.";
        }
        if ($num('compare.exit_threshold_m') >= $num('compare.enter_threshold_m')) {
            $errors[] = "'compare.exit_threshold_m' muss kleiner als 'compare.enter_threshold_m' sein.";
        }
        if ($num('net.backoff_max_s') < $num('net.backoff_base_s')) {
            $errors[] = "'net.backoff_max_s' darf nicht kleiner als 'net.backoff_base_s' sein.";
        }
        if ($num('planner.min_spacing_m') > $num('planner.waypoint_spacing_m')) {
            $errors[] = "'planner.min_spacing_m' darf nicht größer als 'planner.waypoint_spacing_m' sein.";
        }
        if ($num('chunk.max_length_m') < $num('planner.waypoint_spacing_m')) {
            $errors[] = "'chunk.max_length_m' darf nicht kleiner als 'planner.waypoint_spacing_m' sein.";
        }
    }

    private static function isHttpUrl(string $url, bool $allowHttp): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return $scheme === 'https' || ($allowHttp && $scheme === 'http');
    }
}
