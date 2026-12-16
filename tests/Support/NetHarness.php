<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Db\Database;
use App\Db\Migrator;
use App\Net\Backoff;
use App\Net\CircuitBreaker;
use App\Net\NetPolicy;
use App\Net\PoliteHttp;
use App\Net\UsageLimiter;
use App\Repository\ApiUsageRepository;
use App\Repository\HttpCacheRepository;
use App\Repository\ProviderStateRepository;
use App\Routing\BRouterProvider;
use App\Routing\DataVersionProbe;
use App\Support\FrozenClock;
use App\Support\Logger;
use App\Support\SeededRandom;

/**
 * The step-4 object graph on an in-memory database with fake HTTP, sleeper and alert sink.
 */
final class NetHarness
{
    public const USER_AGENT = 'OSM-Route-Monitor/9.9.9 (+mailto:admin@example.test)';

    public readonly Database $db;
    public readonly FrozenClock $clock;
    public readonly FakeHttpClient $client;
    public readonly FakeSleeper $sleeper;
    public readonly RecordingAlertSink $alerts;
    public readonly NetPolicy $policy;
    public readonly ProviderStateRepository $state;
    public readonly ApiUsageRepository $usage;
    public readonly HttpCacheRepository $cache;
    public readonly UsageLimiter $limiter;
    public readonly CircuitBreaker $breaker;
    public readonly PoliteHttp $http;
    public readonly DataVersionProbe $probe;
    public readonly BRouterProvider $brouter;

    /** @param array<string,mixed> $configExtra */
    public function __construct(array $configExtra = [])
    {
        $config = TestConfig::create($configExtra);
        $this->clock = new FrozenClock('2027-01-15T12:00:00Z');
        $random = new SeededRandom(7);
        $this->db = Database::memory();
        (new Migrator($this->db, dirname(__DIR__, 2) . '/migrations', $this->clock))->migrate();

        $this->client = new FakeHttpClient();
        $this->sleeper = new FakeSleeper($this->clock);
        $this->alerts = new RecordingAlertSink();
        $this->policy = NetPolicy::fromConfig($config);
        $this->state = new ProviderStateRepository($this->db);
        $this->usage = new ApiUsageRepository($this->db);
        $this->cache = new HttpCacheRepository($this->db);
        $logger = Logger::null($this->clock);
        $this->limiter = new UsageLimiter($this->usage, $this->clock, $this->policy->dailyLimits);
        $this->breaker = new CircuitBreaker(
            $this->state,
            $this->clock,
            new Backoff($this->policy->backoffBaseS, $this->policy->backoffMaxS, $random),
            $this->policy,
            $this->alerts,
            $logger,
        );
        $this->http = new PoliteHttp(
            $this->client,
            $this->limiter,
            $this->breaker,
            $this->state,
            $this->clock,
            $this->sleeper,
            $logger,
            $this->policy,
            self::USER_AGENT,
        );
        $this->probe = new DataVersionProbe(
            $this->http,
            $this->cache,
            $this->clock,
            $config->nullableString('brouter.segments_url'),
            $config->nullableString('brouter.profiles_url'),
            $config->int('brouter.snapshot_lag_hours'),
        );
        $this->brouter = new BRouterProvider(
            $this->http,
            $this->probe,
            $this->clock,
            $this->policy,
            $config->string('brouter.base_url'),
            $config->int('brouter.timeout_s'),
            $config->int('brouter.max_points_per_request'),
        );
    }
}
