<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\App\Config;
use App\App\Container;
use App\App\Kernel;
use App\Db\Database;
use App\Http\Csrf;
use App\Http\Request;
use App\Http\Response;
use App\Http\Session;
use App\Net\AlertSink;
use App\Net\HttpClient;
use App\Notify\Mailer;
use App\Routing\RoutingProvider;
use App\Support\Clock;
use App\Support\FrozenClock;
use App\Support\Logger;
use App\Support\Random;
use App\Support\SeededRandom;
use App\Repository\RouteRepository;
use App\Support\Sleeper;

/**
 * A fully wired application with in-memory DB/session and a frozen clock, simulating a single browser.
 */
final class TestApp
{
    public readonly TempDir $tmp;
    public readonly Database $db;
    public readonly FrozenClock $clock;
    public readonly Session $session;
    public readonly Kernel $kernel;
    public readonly Container $container;
    public readonly FakeHttpClient $httpClient;
    public readonly FakeSleeper $sleeper;
    public readonly RecordingMailer $mailer;
    public readonly RecordingAlertSink $alerts;

    /**
     * @param array<string,mixed> $configExtra
     * @param array<class-string, \Closure> $serviceOverrides extra container factories (HttpClient, Sleeper, …)
     */
    public function __construct(array $configExtra = [], array $serviceOverrides = [], ?string $sqlitePath = null)
    {
        $root = dirname(__DIR__, 2);
        $this->tmp = new TempDir();
        $config = TestConfig::create(['paths' => ['data_dir' => $this->tmp->path]] + $configExtra);

        $this->clock = new FrozenClock('2027-01-15T12:00:00Z');
        $random = new SeededRandom(42);
        $this->db = $sqlitePath === null ? Database::memory() : Database::open($sqlitePath);
        $this->session = Session::inMemory($this->clock, $random, $config->int('auth.session_idle_s'));
        $this->httpClient = new FakeHttpClient();
        $this->sleeper = new FakeSleeper($this->clock);
        $this->mailer = new RecordingMailer();
        $this->alerts = new RecordingAlertSink();

        $migrator = new \App\Db\Migrator($this->db, $root . '/migrations', $this->clock);
        $migrator->migrate();

        $overrides = [
            Clock::class => fn (): Clock => $this->clock,
            Random::class => fn (): Random => $random,
            Database::class => fn (): Database => $this->db,
            Session::class => fn (): Session => $this->session,
            HttpClient::class => fn (): HttpClient => $this->httpClient,
            Sleeper::class => fn (): Sleeper => $this->sleeper,
            AlertSink::class => fn (): AlertSink => $this->alerts,
            Mailer::class => fn (): Mailer => $this->mailer,
        ] + $serviceOverrides;

        $this->container = Kernel::buildContainer($config, $root, $overrides);
        $this->kernel = new Kernel($this->container);
    }

    public function __destruct()
    {
        $this->tmp->remove();
    }

    public function routes(): RouteRepository
    {
        return $this->container->get(RouteRepository::class);
    }

    public function config(): Config
    {
        return $this->container->get(Config::class);
    }

    public function logger(): Logger
    {
        return $this->container->get(Logger::class);
    }

    public function logFile(): string
    {
        return $this->tmp->path . '/logs/app-' . $this->clock->now()->format('Y-m') . '.log';
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $headers
     */
    public function request(string $method, string $path, array $query = [], array $post = [], array $headers = [], string $ip = '203.0.113.7'): Response
    {
        return $this->kernel->handle(Request::create($method, $path, $query, $post, $headers, ['REMOTE_ADDR' => $ip]));
    }

    /** The CSRF token of the current session (as embedded in a rendered form). */
    public function csrfToken(): string
    {
        return $this->container->get(Csrf::class)->token();
    }

    /**
     * POST with the valid CSRF token of the current session.
     *
     * @param array<string,mixed> $post
     */
    public function postWithCsrf(string $path, array $post = [], string $ip = '203.0.113.7'): Response
    {
        return $this->request('POST', $path, [], $post + ['_csrf' => $this->csrfToken()], [], $ip);
    }

    /**
     * Multipart POST with the valid CSRF token.
     *
     * @param array<string,mixed> $post
     * @param array<string,\App\Http\UploadedFile> $files
     */
    public function postFilesWithCsrf(string $path, array $post, array $files, string $ip = '203.0.113.7'): Response
    {
        return $this->kernel->handle(Request::create(
            'POST',
            $path,
            [],
            $post + ['_csrf' => $this->csrfToken()],
            [],
            ['REMOTE_ADDR' => $ip],
            $files,
        ));
    }

    public function login(): Response
    {
        return $this->postWithCsrf('/login', ['password' => TestConfig::PASSWORD]);
    }
}
