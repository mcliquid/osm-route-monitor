<?php

declare(strict_types=1);

namespace App\App;

use App\Attribution\AttributionService;
use App\Attribution\OsmApiClient;
use App\Compare\CompareConfig;
use App\Controller\ApiController;
use App\Controller\AuthController;
use App\Controller\FindingController;
use App\Controller\HomeController;
use App\Controller\OpsController;
use App\Controller\RouteController;
use App\Controller\RunController;
use App\Controller\SetupController;
use App\Db\Database;
use App\Db\Migrator;
use App\Finding\FindingConfig;
use App\Finding\FindingService;
use App\Gpx\GpxLimits;
use App\Gpx\GpxValidator;
use App\Http\Auth;
use App\Http\Csrf;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Http\SecurityHeaders;
use App\Http\Session;
use App\Job\CheckFlow;
use App\Job\JobRunner;
use App\Job\Lease;
use App\Job\RoutingStep;
use App\Job\RunCompletion;
use App\Job\Scheduler;
use App\Job\SetupFlow;
use App\Net\AlertSink;
use App\Net\Backoff;
use App\Net\CircuitBreaker;
use App\Net\CurlHttpClient;
use App\Net\HttpClient;
use App\Net\NetPolicy;
use App\Net\PoliteHttp;
use App\Net\UsageLimiter;
use App\Notify\FeedBuilder;
use App\Notify\Mailer;
use App\Notify\MailFunctionMailer;
use App\Notify\Notifier;
use App\Notify\NotifierAlertSink;
use App\Notify\NullMailer;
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
use App\Repository\LoginAttemptRepository;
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
use App\Routing\BRouterProvider;
use App\Routing\DataVersionProbe;
use App\Routing\FakeRoutingProvider;
use App\Routing\RoutingProvider;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\NativeSleeper;
use App\Support\Random;
use App\Support\SecureRandom;
use App\Support\Sleeper;
use App\Support\SystemClock;
use Closure;
use ErrorException;
use Throwable;

/**
 * Wires the application together and runs the three entry points (web, cron, feed).
 *
 * Web pipeline: session -> route match (404/405) -> login required -> CSRF on POST -> controller
 * -> security headers. Any uncaught exception is logged and turned into a generic error page.
 */
final class Kernel
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Production start-up: load and validate the configuration, set UTC and error handling, wire services.
     *
     * @throws ConfigException
     */
    public static function create(string $root): self
    {
        $config = Config::load(
            $root . '/config/config.php',
            $root . '/config/config.example.php',
            $root . '/src/version.php',
        );
        date_default_timezone_set('UTC');
        self::installErrorHandling($config);

        return new self(self::buildContainer($config, $root));
    }

    /**
     * Runs one request of the given entry point ("web", "cron" or "feed") and sends the response.
     */
    public static function main(string $root, string $entry): void
    {
        try {
            if ($entry === 'cron') {
                @set_time_limit(0);
            }
            $kernel = self::create($root);
            $request = Request::fromGlobals();
            $response = match ($entry) {
                'cron' => $kernel->handleCron($request),
                'feed' => $kernel->handleFeed($request),
                'smoke' => $kernel->handleSmoke($request, $root),
                default => $kernel->handle($request),
            };
        } catch (Throwable $e) {
            error_log('OSM Route Monitor: start-up failed: ' . $e::class . ': ' . Logger::maskUrl($e->getMessage()));
            $response = match ($entry) {
                'cron' => Response::text('ORM-CRON-FEHLER: Start fehlgeschlagen, siehe Fehlerlog.', 500),
                'feed' => Response::text('', 500),
                'smoke' => Response::text('ORM-SMOKE-FEHLER: Start fehlgeschlagen, siehe Fehlerlog.', 500),
                default => Response::text('Interner Fehler. Details stehen im Fehlerlog des Servers.', 500),
            };
            $response = (new SecurityHeaders())->apply($response);
        }

        $response->send();
    }

    /**
     * @param array<class-string, Closure(Container): object> $overrides replacement factories (tests)
     */
    public static function buildContainer(Config $config, string $root, array $overrides = []): Container
    {
        $c = new Container();
        $dataDir = rtrim($config->string('paths.data_dir'), '/\\');
        $secureCookie = str_starts_with($config->string('app.base_url'), 'https://');

        $c->set(Config::class, static fn (): Config => $config);
        $c->set(Clock::class, static fn (): Clock => new SystemClock());
        $c->set(Random::class, static fn (): Random => new SecureRandom());
        $c->set(Logger::class, static fn (Container $c): Logger => new Logger($dataDir . '/logs', $c->get(Clock::class)));
        $c->set(Database::class, static function (Container $c) use ($dataDir, $root): Database {
            $db = Database::open($dataDir . '/app.sqlite');
            (new Migrator($db, $root . '/migrations', $c->get(Clock::class)))->migrate();

            return $db;
        });
        $c->set(Session::class, static fn (Container $c): Session => Session::native(
            $c->get(Clock::class),
            $c->get(Random::class),
            $c->get(Config::class)->int('auth.session_idle_s'),
            $secureCookie,
            $dataDir . '/sessions',
        ));
        $c->set(Csrf::class, static fn (Container $c): Csrf => new Csrf($c->get(Session::class), $c->get(Random::class)));
        $c->set(LoginAttemptRepository::class, static fn (Container $c): LoginAttemptRepository => new LoginAttemptRepository($c->get(Database::class)));
        $c->set(Auth::class, static fn (Container $c): Auth => new Auth(
            $c->get(Session::class),
            $c->get(Csrf::class),
            $c->get(Config::class),
            $c->get(LoginAttemptRepository::class),
            $c->get(Clock::class),
        ));
        $c->set(SecurityHeaders::class, static fn (): SecurityHeaders => new SecurityHeaders());
        $c->set(Flash::class, static fn (Container $c): Flash => new Flash($c->get(Session::class)));
        $c->set(View::class, static fn (Container $c): View => new View(
            $root . '/templates',
            $c->get(Csrf::class),
            $c->get(Auth::class),
            $c->get(Config::class),
            $c->get(Flash::class),
        ));

        self::registerRepositories($c);
        $c->set(GpxStorage::class, static fn (): GpxStorage => new GpxStorage($dataDir));
        $c->set(GpxValidator::class, static fn (Container $c): GpxValidator => new GpxValidator(GpxLimits::fromConfig($c->get(Config::class))));
        $c->set(RouteService::class, static fn (Container $c): RouteService => new RouteService(
            $c->get(Database::class),
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(RunRepository::class),
            $c->get(GpxStorage::class),
            $c->get(GpxValidator::class),
            $c->get(Clock::class),
            $c->get(Logger::class),
            $c->get(Config::class)->string('routing.profile_default'),
        ));
        self::registerNetworkServices($c, $config, $dataDir);
        self::registerDomainServices($c, $config, $dataDir);
        self::registerControllers($c);

        $c->set(Router::class, static function (): Router {
            $router = new Router();
            self::registerRoutes($router);

            return $router;
        });

        foreach ($overrides as $id => $factory) {
            $c->set($id, $factory);
        }

        return $c;
    }

    private static function registerRepositories(Container $c): void
    {
        $c->set(RouteRepository::class, static fn (Container $c): RouteRepository => new RouteRepository($c->get(Database::class)));
        $c->set(ReferenceRepository::class, static fn (Container $c): ReferenceRepository => new ReferenceRepository($c->get(Database::class)));
        $c->set(RunRepository::class, static fn (Container $c): RunRepository => new RunRepository($c->get(Database::class)));
        $c->set(WaypointSetRepository::class, static fn (Container $c): WaypointSetRepository => new WaypointSetRepository($c->get(Database::class)));
        $c->set(ChunkRepository::class, static fn (Container $c): ChunkRepository => new ChunkRepository($c->get(Database::class)));
        $c->set(DeviationRepository::class, static fn (Container $c): DeviationRepository => new DeviationRepository($c->get(Database::class)));
        $c->set(FindingRepository::class, static fn (Container $c): FindingRepository => new FindingRepository($c->get(Database::class)));
        $c->set(AttributionRepository::class, static fn (Container $c): AttributionRepository => new AttributionRepository($c->get(Database::class)));
        $c->set(ChangesetRepository::class, static fn (Container $c): ChangesetRepository => new ChangesetRepository($c->get(Database::class)));
        $c->set(NotificationRepository::class, static fn (Container $c): NotificationRepository => new NotificationRepository($c->get(Database::class)));
        $c->set(ManualCheckRepository::class, static fn (Container $c): ManualCheckRepository => new ManualCheckRepository($c->get(Database::class)));
        $c->set(LockRepository::class, static fn (Container $c): LockRepository => new LockRepository($c->get(Database::class)));
        $c->set(MaintenanceRepository::class, static fn (Container $c): MaintenanceRepository => new MaintenanceRepository($c->get(Database::class)));
    }

    private static function registerNetworkServices(Container $c, Config $config, string $dataDir): void
    {
        $c->set(NetPolicy::class, static fn (): NetPolicy => NetPolicy::fromConfig($config));
        $c->set(Sleeper::class, static fn (): Sleeper => new NativeSleeper());
        $c->set(Mailer::class, static fn (Container $c): Mailer => $c->get(Config::class)->bool('mail.enabled')
            ? new MailFunctionMailer()
            : new NullMailer());
        $c->set(AlertSink::class, static fn (Container $c): AlertSink => new NotifierAlertSink(
            static fn (): Notifier => $c->get(Notifier::class),
        ));
        $c->set(HttpClient::class, static fn (): HttpClient => new CurlHttpClient($config->string('app.env') === 'dev'));
        $c->set(ProviderStateRepository::class, static fn (Container $c): ProviderStateRepository => new ProviderStateRepository($c->get(Database::class)));
        $c->set(ApiUsageRepository::class, static fn (Container $c): ApiUsageRepository => new ApiUsageRepository($c->get(Database::class)));
        $c->set(HttpCacheRepository::class, static fn (Container $c): HttpCacheRepository => new HttpCacheRepository($c->get(Database::class)));
        $c->set(UsageLimiter::class, static fn (Container $c): UsageLimiter => new UsageLimiter(
            $c->get(ApiUsageRepository::class),
            $c->get(Clock::class),
            $c->get(NetPolicy::class)->dailyLimits,
        ));
        $c->set(CircuitBreaker::class, static fn (Container $c): CircuitBreaker => new CircuitBreaker(
            $c->get(ProviderStateRepository::class),
            $c->get(Clock::class),
            new Backoff($config->int('net.backoff_base_s'), $config->int('net.backoff_max_s'), $c->get(Random::class)),
            $c->get(NetPolicy::class),
            $c->get(AlertSink::class),
            $c->get(Logger::class),
        ));
        $c->set(PoliteHttp::class, static fn (Container $c): PoliteHttp => new PoliteHttp(
            $c->get(HttpClient::class),
            $c->get(UsageLimiter::class),
            $c->get(CircuitBreaker::class),
            $c->get(ProviderStateRepository::class),
            $c->get(Clock::class),
            $c->get(Sleeper::class),
            $c->get(Logger::class),
            $c->get(NetPolicy::class),
            PoliteHttp::userAgent($config->string('app.version'), $config->string('app.contact_url')),
        ));
        $c->set(DataVersionProbe::class, static fn (Container $c): DataVersionProbe => new DataVersionProbe(
            $c->get(PoliteHttp::class),
            $c->get(HttpCacheRepository::class),
            $c->get(Clock::class),
            $config->nullableString('brouter.segments_url'),
            $config->nullableString('brouter.profiles_url'),
            $config->int('brouter.snapshot_lag_hours'),
        ));
        $c->set(RoutingProvider::class, static function (Container $c) use ($config, $dataDir): RoutingProvider {
            if ($config->string('routing.provider') === 'fake') {
                return FakeRoutingProvider::fromScenarioFile($dataDir . '/fake_scenario.json');
            }

            return new BRouterProvider(
                $c->get(PoliteHttp::class),
                $c->get(DataVersionProbe::class),
                $c->get(Clock::class),
                $c->get(NetPolicy::class),
                $config->string('brouter.base_url'),
                $config->int('brouter.timeout_s'),
                $config->int('brouter.max_points_per_request'),
            );
        });
    }

    private static function registerDomainServices(Container $c, Config $config, string $dataDir): void
    {
        $c->set(PlannerConfig::class, static fn (): PlannerConfig => PlannerConfig::fromConfig($config));
        $c->set(ChunkConfig::class, static fn (): ChunkConfig => ChunkConfig::fromConfig($config));
        $c->set(CompareConfig::class, static fn (): CompareConfig => CompareConfig::fromConfig($config));
        $c->set(FindingConfig::class, static fn (): FindingConfig => FindingConfig::fromConfig($config));

        $c->set(Notifier::class, static fn (Container $c): Notifier => new Notifier(
            $c->get(Config::class),
            $c->get(Clock::class),
            $c->get(NotificationRepository::class),
            $c->get(FindingRepository::class),
            $c->get(DeviationRepository::class),
            $c->get(AttributionRepository::class),
            $c->get(ChangesetRepository::class),
            $c->get(RouteRepository::class),
            $c->get(RunRepository::class),
            $c->get(Mailer::class),
            $c->get(Logger::class),
        ));
        $c->set(FeedBuilder::class, static fn (Container $c): FeedBuilder => new FeedBuilder(
            $c->get(FindingRepository::class),
            $c->get(Config::class)->string('app.base_url'),
            $c->get(Config::class)->bool('mail.notify_geometry_shift'),
        ));
        $c->set(Maintenance::class, static function (Container $c) use ($dataDir): Maintenance {
            return new Maintenance(
                $c->get(Config::class),
                $c->get(Clock::class),
                $c->get(MaintenanceRepository::class),
                $c->get(HttpCacheRepository::class),
                $c->get(RunRepository::class),
                $c->get(Notifier::class),
                $c->get(Logger::class),
                $dataDir,
            );
        });
        $c->set(Exporter::class, static function (Container $c) use ($dataDir): Exporter {
            return new Exporter(
                $c->get(Clock::class),
                $c->get(MaintenanceRepository::class),
                $c->get(RouteRepository::class),
                $c->get(GpxStorage::class),
                $dataDir,
            );
        });
        $c->set(OsmApiClient::class, static fn (Container $c): OsmApiClient => new OsmApiClient(
            $c->get(PoliteHttp::class),
            $c->get(ChangesetRepository::class),
            $c->get(Clock::class),
            $c->get(Config::class)->string('osm_api.base_url'),
            $c->get(Config::class)->bool('osm_api.enabled'),
        ));
        $c->set(AttributionService::class, static fn (Container $c): AttributionService => new AttributionService(
            $c->get(Config::class),
            $c->get(Clock::class),
            $c->get(PoliteHttp::class),
            $c->get(HttpCacheRepository::class),
            $c->get(AttributionRepository::class),
            $c->get(DeviationRepository::class),
            $c->get(FindingRepository::class),
            $c->get(RunRepository::class),
            $c->get(OsmApiClient::class),
            new Backoff($config->int('net.backoff_base_s'), $config->int('net.backoff_max_s'), $c->get(Random::class)),
            $c->get(Logger::class),
        ));
        $c->set(Scheduler::class, static fn (Container $c): Scheduler => new Scheduler(
            $c->get(Database::class),
            $c->get(Config::class),
            $c->get(Clock::class),
            $c->get(Random::class),
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(RunRepository::class),
            $c->get(ManualCheckRepository::class),
            $c->get(ProviderStateRepository::class),
            $c->get(UsageLimiter::class),
            $c->get(Notifier::class),
            $c->get(Logger::class),
        ));
        $c->set(FindingService::class, static fn (Container $c): FindingService => new FindingService(
            $c->get(Database::class),
            $c->get(FindingRepository::class),
            $c->get(DeviationRepository::class),
            $c->get(Scheduler::class),
            $c->get(Clock::class),
            $c->get(FindingConfig::class),
        ));
        $c->set(RoutingStep::class, static fn (Container $c): RoutingStep => new RoutingStep(
            $c->get(ChunkRepository::class),
            $c->get(RoutingProvider::class),
            $c->get(Clock::class),
            new Backoff($config->int('net.backoff_base_s'), $config->int('net.backoff_max_s'), $c->get(Random::class)),
            $c->get(Notifier::class),
            $c->get(Logger::class),
            $config->int('net.max_attempts'),
        ));
        $c->set(SetupFlow::class, static fn (Container $c): SetupFlow => new SetupFlow(
            $c->get(Database::class),
            $c->get(Clock::class),
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(WaypointSetRepository::class),
            $c->get(RunRepository::class),
            $c->get(ChunkRepository::class),
            $c->get(RoutingProvider::class),
            $c->get(RoutingStep::class),
            $c->get(FindingService::class),
            $c->get(Scheduler::class),
            $c->get(Logger::class),
            $c->get(PlannerConfig::class),
            $c->get(ChunkConfig::class),
        ));
        $c->set(RunCompletion::class, static fn (Container $c): RunCompletion => new RunCompletion(
            $c->get(Database::class),
            $c->get(Clock::class),
            $c->get(RunRepository::class),
            $c->get(Scheduler::class),
            $c->get(Notifier::class),
            $c->get(Logger::class),
        ));
        $c->set(CheckFlow::class, static fn (Container $c): CheckFlow => new CheckFlow(
            $c->get(Database::class),
            $c->get(Config::class),
            $c->get(Clock::class),
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(WaypointSetRepository::class),
            $c->get(RunRepository::class),
            $c->get(ChunkRepository::class),
            $c->get(DeviationRepository::class),
            $c->get(RoutingProvider::class),
            $c->get(RoutingStep::class),
            $c->get(FindingService::class),
            $c->get(AttributionService::class),
            $c->get(RunCompletion::class),
            $c->get(CompareConfig::class),
        ));
        $c->set(Lease::class, static fn (Container $c): Lease => new Lease(
            $c->get(LockRepository::class),
            $c->get(Clock::class),
            $c->get(Random::class),
            $c->get(Config::class)->int('cron.lease_s'),
        ));
        $c->set(JobRunner::class, static fn (Container $c): JobRunner => new JobRunner(
            $c->get(Clock::class),
            $c->get(Lease::class),
            $c->get(PoliteHttp::class),
            $c->get(Scheduler::class),
            $c->get(SetupFlow::class),
            $c->get(CheckFlow::class),
            $c->get(RunRepository::class),
            $c->get(Maintenance::class),
            $c->get(Notifier::class),
            $c->get(Logger::class),
        ));
    }

    private static function registerControllers(Container $c): void
    {
        $c->set(HomeController::class, static fn (Container $c): HomeController => new HomeController(
            $c->get(View::class),
            $c->get(RouteRepository::class),
            $c->get(RunRepository::class),
            $c->get(FindingRepository::class),
            $c->get(ProviderStateRepository::class),
            $c->get(UsageLimiter::class),
            $c->get(Maintenance::class),
            $c->get(Notifier::class),
            $c->get(Config::class),
        ));
        $c->set(RouteController::class, static fn (Container $c): RouteController => new RouteController(
            $c->get(View::class),
            $c->get(RouteRepository::class),
            $c->get(RouteService::class),
            $c->get(RunRepository::class),
            $c->get(FindingRepository::class),
            $c->get(Scheduler::class),
            $c->get(SetupFlow::class),
            $c->get(JobRunner::class),
            $c->get(Flash::class),
            $c->get(Config::class),
        ));
        $c->set(SetupController::class, static fn (Container $c): SetupController => new SetupController(
            $c->get(View::class),
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(WaypointSetRepository::class),
            $c->get(RunRepository::class),
            $c->get(SetupFlow::class),
            $c->get(JobRunner::class),
            $c->get(Flash::class),
        ));
        $c->set(RunController::class, static fn (Container $c): RunController => new RunController(
            $c->get(View::class),
            $c->get(RunRepository::class),
            $c->get(RouteRepository::class),
            $c->get(ChunkRepository::class),
            $c->get(DeviationRepository::class),
        ));
        $c->set(FindingController::class, static fn (Container $c): FindingController => new FindingController(
            $c->get(View::class),
            $c->get(FindingRepository::class),
            $c->get(FindingService::class),
            $c->get(DeviationRepository::class),
            $c->get(AttributionRepository::class),
            $c->get(ChangesetRepository::class),
            $c->get(RouteRepository::class),
            $c->get(Flash::class),
        ));
        $c->set(ApiController::class, static fn (Container $c): ApiController => new ApiController(
            $c->get(RouteRepository::class),
            $c->get(ReferenceRepository::class),
            $c->get(RunRepository::class),
            $c->get(WaypointSetRepository::class),
            $c->get(FindingRepository::class),
            $c->get(DeviationRepository::class),
            $c->get(AttributionRepository::class),
        ));
        $c->set(OpsController::class, static fn (Container $c): OpsController => new OpsController($c->get(Exporter::class)));
        $c->set(AuthController::class, static fn (Container $c): AuthController => new AuthController(
            $c->get(View::class),
            $c->get(Auth::class),
        ));
    }

    public static function registerRoutes(Router $router): void
    {
        $router->get('/', [HomeController::class, 'index']);
        $router->get('/login', [AuthController::class, 'showLogin'], public: true);
        $router->post('/login', [AuthController::class, 'login'], public: true);
        $router->post('/logout', [AuthController::class, 'logout']);

        $router->get('/routes/new', [RouteController::class, 'newForm']);
        $router->post('/routes', [RouteController::class, 'create']);
        $router->get('/routes/{id}', [RouteController::class, 'show']);
        $router->post('/routes/{id}/rename', [RouteController::class, 'rename']);
        $router->post('/routes/{id}/delete', [RouteController::class, 'delete']);
        $router->post('/routes/{id}/restore', [RouteController::class, 'restore']);
        $router->post('/routes/{id}/purge', [RouteController::class, 'purge']);
        $router->post('/routes/{id}/pause', [RouteController::class, 'pause']);
        $router->post('/routes/{id}/resume', [RouteController::class, 'resume']);
        $router->post('/routes/{id}/check', [RouteController::class, 'check']);
        $router->post('/routes/{id}/rebase', [RouteController::class, 'rebase']);
        $router->get('/download/routes/{id}/{kind}.gpx', [RouteController::class, 'download']);

        $router->get('/routes/{id}/setup', [SetupController::class, 'show']);
        $router->post('/routes/{id}/setup/start', [SetupController::class, 'start']);
        $router->post('/setup/waypoints', [SetupController::class, 'saveWaypoints']);
        $router->post('/setup/confirm', [SetupController::class, 'confirm']);

        $router->get('/runs/{id}', [RunController::class, 'show']);
        $router->get('/findings', [FindingController::class, 'index']);
        $router->get('/findings/{id}', [FindingController::class, 'show']);
        $router->post('/findings/{id}/transition', [FindingController::class, 'transition']);

        $router->get('/api/routes/{id}/map', [ApiController::class, 'routeMap']);
        $router->get('/api/runs/{id}/map', [ApiController::class, 'runMap']);
        $router->get('/api/findings/{id}/map', [ApiController::class, 'findingMap']);
        $router->get('/export', [OpsController::class, 'export']);
    }

    public function router(): Router
    {
        return $this->container->get(Router::class);
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (Throwable $e) {
            $this->container->get(Logger::class)->exception('Unhandled exception', $e, ['path' => $request->path]);
            $response = $this->errorResponse($request, 500, 'Es ist ein interner Fehler aufgetreten. Details stehen im Log.');
        }

        return $this->container->get(SecurityHeaders::class)->apply($response);
    }

    public function handleCron(Request $request): Response
    {
        $logger = $this->container->get(Logger::class);

        try {
            $given = $request->queryString('t');
            if ($given === null || !hash_equals($this->container->get(Config::class)->string('cron.token'), $given)) {
                $logger->warning('cron request rejected', ['uri' => $request->uri]);
                $response = Response::empty(403);
            } else {
                $result = $this->container->get(JobRunner::class)->runLocked(
                    $this->container->get(Config::class)->int('cron.time_budget_s'),
                );
                if ($result !== null) {
                    $this->container->get(Maintenance::class)->recordCronSlice();
                }
                $logger->info('cron slice', ['result' => $result]);
                $response = Response::empty(204);
            }
        } catch (Throwable $e) {
            $logger->exception('cron failed', $e);
            $response = Response::text('ORM-CRON-FEHLER: Unerwarteter Fehler, siehe Log.', 500);
        }

        return $this->container->get(SecurityHeaders::class)->apply($response);
    }

    public function handleSmoke(Request $request, string $root): Response
    {
        $config = $this->container->get(Config::class);
        $given = $request->queryString('t');
        if ($given === null || !hash_equals($config->string('cron.token'), $given)) {
            $this->container->get(Logger::class)->warning('smoke request rejected', ['uri' => $request->uri]);

            return $this->container->get(SecurityHeaders::class)->apply(Response::empty(403));
        }
        $results = \App\Ops\HostingSmoke::runLocal($root);
        $failed = 0;
        foreach ($results as $row) {
            if (!$row['ok']) {
                $failed++;
            }
        }

        return $this->container->get(SecurityHeaders::class)->apply(
            Response::text(\App\Ops\HostingSmoke::formatText($results), $failed === 0 ? 200 : 500),
        );
    }

    public function handleFeed(Request $request): Response
    {
        $given = $request->queryString('t');
        if ($given === null || !hash_equals($this->container->get(Config::class)->string('feed.token'), $given)) {
            return $this->container->get(SecurityHeaders::class)->apply(Response::empty(404));
        }

        $feed = $this->container->get(FeedBuilder::class)->build();
        $etag = $feed['etag'];
        $ifNoneMatch = $request->header('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) {
            $response = Response::empty(304)->withHeader('ETag', $etag);
        } else {
            $response = new Response(200, $feed['xml'], ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
            $response = $response->withHeader('ETag', $etag);
            if ($feed['last_modified'] !== null) {
                $response = $response->withHeader('Last-Modified', $feed['last_modified']);
            }
        }

        return $this->container->get(SecurityHeaders::class)->apply($response);
    }

    private function dispatch(Request $request): Response
    {
        $this->container->get(Session::class)->beginRequest();

        $match = $this->router()->match($request->method, $request->path);
        $route = $match->route;
        if ($route === null) {
            if ($match->isMethodNotAllowed()) {
                return $this->errorResponse($request, 405, 'Diese Methode ist hier nicht erlaubt.')
                    ->withHeader('Allow', implode(', ', $match->allowedMethods));
            }

            return $this->errorResponse($request, 404, 'Die Seite wurde nicht gefunden.');
        }

        if (!$route->public && !$this->container->get(Auth::class)->check()) {
            return str_starts_with($request->path, '/api/')
                ? Response::json(['error' => 'Nicht angemeldet.'], 401)
                : Response::redirect('/login');
        }

        if ($route->isStateChanging() && !$this->container->get(Csrf::class)->verify($request)) {
            return $this->errorResponse($request, 403, 'Das Sicherheits-Token ist ungültig oder fehlt. Bitte die Seite neu laden und erneut versuchen.');
        }

        $handler = $route->handler;
        if ($handler instanceof Closure) {
            $result = $handler($request, $match->params);
        } else {
            [$class, $method] = $handler;
            $result = $this->container->get($class)->$method($request, $match->params);
        }
        if (!$result instanceof Response) {
            throw new \LogicException('Route handler did not return a Response.');
        }

        return $result;
    }

    private function errorResponse(Request $request, int $status, string $message): Response
    {
        if (str_starts_with($request->path, '/api/')) {
            return Response::json(['error' => $message], $status);
        }

        $titles = [403 => 'Zugriff verweigert', 404 => 'Nicht gefunden', 405 => 'Methode nicht erlaubt', 500 => 'Interner Fehler'];
        try {
            $html = $this->container->get(View::class)->render('error', [
                'title' => $titles[$status] ?? 'Fehler',
                'status' => $status,
                'message' => $message,
            ]);

            return Response::html($html, $status);
        } catch (Throwable) {
            return Response::text($message, $status);
        }
    }

    private static function installErrorHandling(Config $config): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', $config->string('app.env') === 'dev' ? '1' : '0');
        ini_set('log_errors', '1');

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                error_log("OSM Route Monitor: deprecated: {$message} in " . basename($file) . ":{$line}");

                return true;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });
    }
}
