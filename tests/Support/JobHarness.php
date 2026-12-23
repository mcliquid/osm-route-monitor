<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\App\Config;
use App\Attribution\AttributionService;
use App\Attribution\OsmApiClient;
use App\Compare\CompareConfig;
use App\Db\Database;
use App\Db\Migrator;
use App\Finding\FindingConfig;
use App\Finding\FindingService;
use App\Geo\Track;
use App\Gpx\GpxLimits;
use App\Gpx\GpxValidator;
use App\Job\CheckFlow;
use App\Job\JobRunner;
use App\Job\Lease;
use App\Job\RoutingStep;
use App\Job\RunCompletion;
use App\Job\Scheduler;
use App\Job\SetupFlow;
use App\Net\Backoff;
use App\Net\CircuitBreaker;
use App\Net\NetPolicy;
use App\Net\PoliteHttp;
use App\Net\UsageLimiter;
use App\Notify\FeedBuilder;
use App\Notify\Notifier;
use App\Ops\Exporter;
use App\Ops\Maintenance;
use App\Planning\ChunkConfig;
use App\Planning\PlannerConfig;
use App\Repository\ApiUsageRepository;
use App\Repository\AttributionRepository;
use App\Repository\ChangesetRepository;
use App\Repository\ChunkRepository;
use App\Repository\DeviationRepository;
use App\Repository\FindingRepository;
use App\Repository\HttpCacheRepository;
use App\Repository\LockRepository;
use App\Repository\MaintenanceRepository;
use App\Repository\ManualCheckRepository;
use App\Repository\NotificationRepository;
use App\Repository\ProviderStateRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Repository\WaypointSetRepository;
use App\Routes\GpxStorage;
use App\Routes\RouteService;
use App\Routing\DataVersion;
use App\Routing\FakeRoutingProvider;
use App\Routing\RoutingProvider;
use App\Support\FrozenClock;
use App\Support\Logger;
use App\Support\SeededRandom;
use App\Support\Time;

/**
 * Full domain object graph for SPECIFICATION steps 6–11 tests (no HTTP Kernel wiring required).
 */
final class JobHarness
{
    public readonly TempDir $tmp;
    public readonly Config $config;
    public readonly Database $db;
    public readonly FrozenClock $clock;
    public readonly SeededRandom $random;
    public readonly FakeHttpClient $httpClient;
    public readonly FakeSleeper $sleeper;
    public readonly RecordingMailer $mailer;
    public readonly RecordingAlertSink $alerts;
    public readonly FakeRoutingProvider $fake;
    public readonly RoutingProvider $provider;
    public readonly TimedRoutingProvider|null $timed;

    public readonly RouteRepository $routes;
    public readonly ReferenceRepository $references;
    public readonly WaypointSetRepository $waypointSets;
    public readonly RunRepository $runs;
    public readonly ChunkRepository $chunks;
    public readonly DeviationRepository $deviations;
    public readonly FindingRepository $findingsRepo;
    public readonly AttributionRepository $attributionsRepo;
    public readonly ChangesetRepository $changesets;
    public readonly NotificationRepository $notifications;
    public readonly ManualCheckRepository $manualChecks;
    public readonly LockRepository $locks;
    public readonly MaintenanceRepository $maintenanceRepo;
    public readonly ProviderStateRepository $providerStates;
    public readonly ApiUsageRepository $usage;
    public readonly HttpCacheRepository $cache;

    public readonly PoliteHttp $http;
    public readonly RouteService $routeService;
    public readonly Scheduler $scheduler;
    public readonly FindingService $findings;
    public readonly AttributionService $attributions;
    public readonly SetupFlow $setup;
    public readonly CheckFlow $checks;
    public readonly Notifier $notifier;
    public readonly Maintenance $maintenance;
    public readonly Exporter $exporter;
    public readonly FeedBuilder $feed;
    public readonly Lease $lease;
    public readonly JobRunner $runner;
    public readonly GpxStorage $gpx;

    /** @param array<string,mixed> $configExtra */
    public function __construct(
        array $configExtra = [],
        ?FakeRoutingProvider $fake = null,
        bool $timeRequests = false,
        ?string $sqlitePath = null,
        float $requestDurationS = 4.0,
        float $pauseS = 5.0,
    ) {
        $root = dirname(__DIR__, 2);
        $this->tmp = new TempDir();
        $this->config = TestConfig::create(array_replace_recursive([
            'paths' => ['data_dir' => $this->tmp->path],
            'app' => ['env' => 'dev'],
            'routing' => ['provider' => 'fake'],
            'mail' => ['enabled' => true],
            // Finding/job tests that do not cover attribution leave Overpass disabled.
            'attribution' => ['enabled' => false],
            // Wide cron window so scheduled enqueue works at the default noon clock.
            'cron' => ['scheduled_window' => '00:00-23:59'],
        ], $configExtra));

        $this->clock = new FrozenClock('2027-01-15T12:00:00Z');
        $this->random = new SeededRandom(42);
        $this->db = $sqlitePath === null ? Database::memory() : Database::open($sqlitePath);
        (new Migrator($this->db, $root . '/migrations', $this->clock))->migrate();

        $this->httpClient = new FakeHttpClient();
        $this->sleeper = new FakeSleeper($this->clock);
        $this->mailer = new RecordingMailer();
        $this->alerts = new RecordingAlertSink();

        $logger = Logger::null($this->clock);
        $policy = NetPolicy::fromConfig($this->config);

        $this->routes = new RouteRepository($this->db);
        $this->references = new ReferenceRepository($this->db);
        $this->waypointSets = new WaypointSetRepository($this->db);
        $this->runs = new RunRepository($this->db);
        $this->chunks = new ChunkRepository($this->db);
        $this->deviations = new DeviationRepository($this->db);
        $this->findingsRepo = new FindingRepository($this->db);
        $this->attributionsRepo = new AttributionRepository($this->db);
        $this->changesets = new ChangesetRepository($this->db);
        $this->notifications = new NotificationRepository($this->db);
        $this->manualChecks = new ManualCheckRepository($this->db);
        $this->locks = new LockRepository($this->db);
        $this->maintenanceRepo = new MaintenanceRepository($this->db);
        $this->providerStates = new ProviderStateRepository($this->db);
        $this->usage = new ApiUsageRepository($this->db);
        $this->cache = new HttpCacheRepository($this->db);

        $limiter = new UsageLimiter($this->usage, $this->clock, $policy->dailyLimits);
        $breaker = new CircuitBreaker(
            $this->providerStates,
            $this->clock,
            new Backoff($policy->backoffBaseS, $policy->backoffMaxS, $this->random),
            $policy,
            $this->alerts,
            $logger,
        );
        $this->http = new PoliteHttp(
            $this->httpClient,
            $limiter,
            $breaker,
            $this->providerStates,
            $this->clock,
            $this->sleeper,
            $logger,
            $policy,
            PoliteHttp::userAgent($this->config->string('app.version'), $this->config->string('app.contact_url')),
        );

        $this->fake = $fake ?? new FakeRoutingProvider(new Track(GeoFactory::line(3000.0)));
        if ($this->fake->dataVersion(new \App\Geo\BoundingBox(0, 0, 1, 1)) === null) {
            $this->fake->setDataVersion(new DataVersion('fp-v1', Time::parse('2027-01-01T00:00:00Z')));
        }
        if ($this->fake->profileHash('fastbike') === null) {
            $this->fake->setProfileHash('profile-hash-v1');
        }

        if ($timeRequests) {
            $this->timed = new TimedRoutingProvider($this->fake, $this->clock, $this->sleeper, $requestDurationS, $pauseS);
            $this->provider = $this->timed;
        } else {
            $this->timed = null;
            $this->provider = $this->fake;
        }

        $this->gpx = new GpxStorage($this->tmp->path);
        $this->routeService = new RouteService(
            $this->db,
            $this->routes,
            $this->references,
            $this->runs,
            $this->gpx,
            new GpxValidator(GpxLimits::fromConfig($this->config)),
            $this->clock,
            $logger,
            $this->config->string('routing.profile_default'),
        );

        $this->notifier = new Notifier(
            $this->config,
            $this->clock,
            $this->notifications,
            $this->findingsRepo,
            $this->deviations,
            $this->attributionsRepo,
            $this->changesets,
            $this->routes,
            $this->runs,
            $this->mailer,
            $logger,
        );

        $this->scheduler = new Scheduler(
            $this->db,
            $this->config,
            $this->clock,
            $this->random,
            $this->routes,
            $this->references,
            $this->runs,
            $this->manualChecks,
            $this->providerStates,
            $limiter,
            $this->notifier,
            $logger,
        );

        $this->findings = new FindingService(
            $this->db,
            $this->findingsRepo,
            $this->deviations,
            $this->scheduler,
            $this->clock,
            FindingConfig::fromConfig($this->config),
        );

        $osmApi = new OsmApiClient(
            $this->http,
            $this->changesets,
            $this->clock,
            $this->config->string('osm_api.base_url'),
            $this->config->bool('osm_api.enabled'),
        );

        $this->attributions = new AttributionService(
            $this->config,
            $this->clock,
            $this->http,
            $this->cache,
            $this->attributionsRepo,
            $this->deviations,
            $this->findingsRepo,
            $this->runs,
            $osmApi,
            new Backoff($policy->backoffBaseS, $policy->backoffMaxS, $this->random),
            $logger,
        );

        $routingStep = new RoutingStep(
            $this->chunks,
            $this->provider,
            $this->clock,
            new Backoff($policy->backoffBaseS, $policy->backoffMaxS, $this->random),
            $this->notifier,
            $logger,
            $this->config->int('net.max_attempts'),
        );

        $planner = PlannerConfig::fromConfig($this->config);
        $chunkConfig = ChunkConfig::fromConfig($this->config);
        $compare = CompareConfig::fromConfig($this->config);

        $this->setup = new SetupFlow(
            $this->db,
            $this->clock,
            $this->routes,
            $this->references,
            $this->waypointSets,
            $this->runs,
            $this->chunks,
            $this->provider,
            $routingStep,
            $this->findings,
            $this->scheduler,
            $logger,
            $planner,
            $chunkConfig,
        );

        $completion = new RunCompletion($this->db, $this->clock, $this->runs, $this->scheduler, $this->notifier, $logger);

        $this->checks = new CheckFlow(
            $this->db,
            $this->config,
            $this->clock,
            $this->routes,
            $this->references,
            $this->waypointSets,
            $this->runs,
            $this->chunks,
            $this->deviations,
            $this->provider,
            $routingStep,
            $this->findings,
            $this->attributions,
            $completion,
            $compare,
        );

        $this->maintenance = new Maintenance(
            $this->config,
            $this->clock,
            $this->maintenanceRepo,
            $this->cache,
            $this->runs,
            $this->notifier,
            $logger,
            $this->tmp->path,
        );

        $this->exporter = new Exporter(
            $this->clock,
            $this->maintenanceRepo,
            $this->routes,
            $this->gpx,
            $this->tmp->path,
        );

        $this->feed = new FeedBuilder(
            $this->findingsRepo,
            $this->config->string('app.base_url'),
            $this->config->bool('mail.notify_geometry_shift'),
        );

        $this->lease = new Lease(
            $this->locks,
            $this->clock,
            $this->random,
            $this->config->int('cron.lease_s'),
        );

        $this->runner = new JobRunner(
            $this->clock,
            $this->lease,
            $this->http,
            $this->scheduler,
            $this->setup,
            $this->checks,
            $this->runs,
            $this->maintenance,
            $this->notifier,
            $logger,
        );
    }

    public function __destruct()
    {
        $this->tmp->remove();
    }

    /**
     * Drain work until the runner reports no more steps or $maxSlices is hit.
     *
     * @return array{steps:int,mails:int,slices:int}
     */
    public function drain(int $budgetS = 120, int $maxSlices = 200): array
    {
        $steps = 0;
        $mails = 0;
        $slices = 0;
        for ($i = 0; $i < $maxSlices; $i++) {
            $result = $this->runner->runLocked($budgetS);
            $slices++;
            if ($result === null) {
                break;
            }
            $steps += $result['steps'];
            $mails += $result['mails'];
            if ($result['steps'] === 0 && $result['mails'] === 0) {
                $retry = $this->earliestPendingRetry();
                if ($retry === null || Time::parse($retry) <= $this->clock->now()) {
                    break;
                }
                $this->clock->set($retry);
                continue;
            }
            $retry = $this->earliestPendingRetry();
            if ($retry !== null && Time::parse($retry) > $this->clock->now()) {
                $this->clock->set($retry);
            }
        }

        return ['steps' => $steps, 'mails' => $mails, 'slices' => $slices];
    }

    private function earliestPendingRetry(): ?string
    {
        $chunk = $this->db->fetchValue(
            "SELECT MIN(next_attempt_at) FROM check_chunks WHERE status = 'pending' AND next_attempt_at IS NOT NULL",
        );
        $attr = $this->db->fetchValue(
            "SELECT MIN(next_attempt_at) FROM attributions WHERE status = 'pending' AND next_attempt_at IS NOT NULL",
        );
        $times = array_values(array_filter([is_string($chunk) ? $chunk : null, is_string($attr) ? $attr : null]));
        if ($times === []) {
            return null;
        }
        sort($times);

        return $times[0];
    }
}
