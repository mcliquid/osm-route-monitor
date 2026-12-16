<?php

declare(strict_types=1);

namespace App\Net;

use App\App\Config;

/**
 * The "net.*" and "limits.*" configuration as an immutable value object.
 */
final class NetPolicy
{
    public const BROUTER = 'brouter';
    public const OVERPASS = 'overpass';
    public const OSM_API = 'osm_api';

    /** Provider keys (rate-limit scope: pause, backoff, circuit) in configuration order. */
    public const PROVIDERS = [self::BROUTER, self::OVERPASS, self::OSM_API];

    /**
     * @param array<string,int> $pauseS minimum pause between two requests per provider
     * @param array<string,int> $dailyLimits requests per UTC day per usage key (brouter, brouter_probe, overpass, osm_api)
     */
    public function __construct(
        public readonly array $pauseS,
        public readonly array $dailyLimits,
        public readonly int $maxAttempts = 3,
        public readonly int $backoffBaseS = 60,
        public readonly int $backoffMaxS = 21600,
        public readonly int $retryAfterCapS = 86400,
        public readonly int $circuitFailures = 5,
        public readonly int $circuitOpenS = 3600,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        $pause = [];
        foreach (self::PROVIDERS as $provider) {
            $pause[$provider] = $config->int('net.pause_s.' . $provider);
        }

        return new self(
            $pause,
            [
                'brouter' => $config->int('limits.brouter_per_day'),
                'brouter_probe' => $config->int('limits.brouter_probe_per_day'),
                'overpass' => $config->int('limits.overpass_per_day'),
                'osm_api' => $config->int('limits.osm_api_per_day'),
            ],
            $config->int('net.max_attempts'),
            $config->int('net.backoff_base_s'),
            $config->int('net.backoff_max_s'),
            $config->int('net.retry_after_cap_s'),
            $config->int('net.circuit_failures'),
            $config->int('net.circuit_open_s'),
        );
    }
}
