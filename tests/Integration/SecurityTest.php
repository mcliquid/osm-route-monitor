<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\App\Router;
use App\Http\Response;
use App\Http\SecurityHeaders;
use App\Support\Html;
use App\Tests\Support\TestApp;
use App\Tests\Support\TestConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    /** T-SEC-01: five wrong passwords, the sixth attempt is blocked (429); no plain-text IP is stored. */
    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        $app = new TestApp();
        $ip = '198.51.100.23';

        for ($i = 1; $i <= 5; $i++) {
            $response = $app->postWithCsrf('/login', ['password' => 'wrong-' . $i], $ip);
            self::assertSame(200, $response->status);
            self::assertStringContainsString('Das Passwort ist nicht korrekt.', $response->body);
        }

        $blocked = $app->postWithCsrf('/login', ['password' => TestConfig::PASSWORD], $ip);
        self::assertSame(429, $blocked->status);
        self::assertSame('900', $blocked->header('Retry-After'));
        self::assertStringContainsString('Zu viele Fehlversuche', $blocked->body);
        self::assertFalse($this->isLoggedIn($app), 'even the correct password must not work while blocked');

        $rows = $app->db->fetchAll('SELECT ip_hash, success FROM login_attempts');
        self::assertCount(5, $rows);
        foreach ($rows as $row) {
            self::assertSame(0, $row['success']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row['ip_hash']);
            self::assertStringNotContainsString($ip, (string) $row['ip_hash']);
        }
    }

    public function testThrottleExpiresAfterFifteenMinutesAndIsPerIp(): void
    {
        $app = new TestApp();
        for ($i = 0; $i < 5; $i++) {
            $app->postWithCsrf('/login', ['password' => 'wrong'], '198.51.100.23');
        }

        self::assertSame(429, $app->postWithCsrf('/login', ['password' => 'x'], '198.51.100.23')->status);
        self::assertSame(303, $app->postWithCsrf('/login', ['password' => TestConfig::PASSWORD], '198.51.100.99')->status, 'another IP is not affected');

        $app->session->destroy();
        $app->clock->advance('+16 minutes');
        self::assertSame(303, $app->postWithCsrf('/login', ['password' => TestConfig::PASSWORD], '198.51.100.23')->status);
    }

    /** T-SEC-02: successful login changes the session ID; cookie flags are Secure, HttpOnly, SameSite=Strict. */
    public function testSuccessfulLoginRegeneratesSessionId(): void
    {
        $app = new TestApp();
        $app->request('GET', '/login');
        $before = $app->session->id();

        $response = $app->login();

        self::assertSame(303, $response->status);
        self::assertSame('/', $response->header('Location'));
        self::assertNotSame($before, $app->session->id());
        self::assertTrue($this->isLoggedIn($app));
        self::assertStringContainsString('Übersicht', $app->request('GET', '/')->body);
    }

    public function testSessionCookieParameters(): void
    {
        $app = new TestApp();

        self::assertSame(
            ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'],
            $app->session->cookieParams(),
        );
    }

    public function testLogoutRequiresPostAndEndsTheSession(): void
    {
        $app = new TestApp();
        $app->login();
        $before = $app->session->id();

        $response = $app->postWithCsrf('/logout');

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->header('Location'));
        self::assertFalse($this->isLoggedIn($app));
        self::assertNotSame($before, $app->session->id());
    }

    public function testSessionExpiresAfterIdleTimeout(): void
    {
        $app = new TestApp();
        $app->login();
        self::assertSame(200, $app->request('GET', '/')->status);

        $app->clock->advance('+8 hours +1 second');

        $response = $app->request('GET', '/');
        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->header('Location'));
    }

    public function testActivityExtendsTheSession(): void
    {
        $app = new TestApp();
        $app->login();

        for ($i = 0; $i < 3; $i++) {
            $app->clock->advance('+7 hours');
            self::assertSame(200, $app->request('GET', '/')->status);
        }
    }

    /**
     * T-SEC-03: every POST route rejects a missing or wrong CSRF token with 403 and changes nothing.
     *
     * @return array<string,array{string}>
     */
    public static function postRoutes(): array
    {
        $router = new Router();
        \App\App\Kernel::registerRoutes($router);

        $cases = [];
        foreach ($router->routes() as $route) {
            if ($route->method === 'POST') {
                $cases[$route->pattern] = [str_replace('{id}', '1', $route->pattern)];
            }
        }

        return $cases;
    }

    #[DataProvider('postRoutes')]
    public function testPostWithoutOrWithWrongCsrfTokenIsRejected(string $path): void
    {
        $app = new TestApp();
        $app->login();
        $app->csrfToken();
        $sessionBefore = $app->session->id();
        $attemptsBefore = $app->db->fetchValue('SELECT COUNT(*) FROM login_attempts');

        $missing = $app->request('POST', $path, [], ['password' => TestConfig::PASSWORD]);
        $wrong = $app->request('POST', $path, [], ['_csrf' => 'wrong', 'password' => TestConfig::PASSWORD]);
        $headerWrong = $app->request('POST', $path, [], [], ['X-CSRF-Token' => 'wrong']);

        foreach ([$missing, $wrong, $headerWrong] as $response) {
            self::assertSame(403, $response->status);
        }
        self::assertTrue($this->isLoggedIn($app), 'rejected POST must not log the user out');
        self::assertSame($sessionBefore, $app->session->id());
        self::assertSame($attemptsBefore, $app->db->fetchValue('SELECT COUNT(*) FROM login_attempts'), 'login handler must not run without a valid token');
    }

    public function testLoginPostWithoutCsrfTokenIsRejectedForAnonymousUsers(): void
    {
        $app = new TestApp();

        $response = $app->request('POST', '/login', [], ['password' => TestConfig::PASSWORD]);

        self::assertSame(403, $response->status);
        self::assertFalse($this->isLoggedIn($app));
    }

    public function testCsrfTokenInHeaderIsAccepted(): void
    {
        $app = new TestApp();
        $app->login();

        $response = $app->request('POST', '/logout', [], [], ['X-CSRF-Token' => $app->csrfToken()]);

        self::assertSame(303, $response->status);
    }

    /**
     * T-SEC-04: GET on state-changing paths yields 405 with an Allow header.
     *
     * @return array<string,array{string}>
     */
    public static function postOnlyPaths(): array
    {
        return ['/logout' => ['/logout']];
    }

    #[DataProvider('postOnlyPaths')]
    public function testGetOnStateChangingPathIsMethodNotAllowed(string $path): void
    {
        $app = new TestApp();
        $app->login();

        $response = $app->request('GET', $path);

        self::assertSame(405, $response->status);
        self::assertSame('POST', $response->header('Allow'));
        self::assertTrue($this->isLoggedIn($app));
    }

    public function testNoStateChangingGetRoutesExist(): void
    {
        $router = new Router();
        \App\App\Kernel::registerRoutes($router);

        $getPaths = [];
        foreach ($router->routes() as $route) {
            if ($route->method === 'GET') {
                $getPaths[] = $route->pattern;
            }
            self::assertContains($route->method, ['GET', 'POST'], 'only GET and POST are used');
        }
        foreach ($getPaths as $path) {
            self::assertDoesNotMatchRegularExpression('#/(delete|purge|logout|pause|resume|check|rebase|confirm|transition)$#', $path);
        }
    }

    public function testUnknownPathIsNotFound(): void
    {
        $app = new TestApp();

        self::assertSame(404, $app->request('GET', '/does-not-exist')->status);
        self::assertSame(404, $app->request('GET', '/%00')->status);
    }

    /**
     * T-SEC-05: values are escaped in output; JSON is HEX-escaped.
     */
    public function testHtmlEscaping(): void
    {
        $payload = '<script>alert(1)</script>"\'&';

        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;&amp;', Html::e($payload));
        self::assertSame('&lt;b&gt;', e('<b>'));
        self::assertSame('', e(null));
        self::assertSame('42', e(42));
    }

    public function testEscapingRejectsNonScalarValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Html::e(['<script>']);
    }

    public function testJsonResponsesUseHexEscaping(): void
    {
        $body = Response::json(['name' => '<script>alert("x")</script> & \'q\''])->body;

        self::assertStringNotContainsString('<', $body);
        self::assertStringNotContainsString('>', $body);
        self::assertStringNotContainsString('&', $body);
        self::assertStringNotContainsString("'", $body);
        self::assertStringContainsString('\u003Cscript', $body);
    }

    public function testErrorPageEscapesMessageAndTemplatesOnlyEmitEscapedValues(): void
    {
        foreach ($this->templateFiles() as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/<\?=\s*(.+?)\s*\?>/s', $source, $matches);
            foreach ($matches[1] as $expression) {
                $isEscaped = str_starts_with($expression, 'e(');
                $isLayoutContent = $expression === '$content' && basename($file) === 'layout.php';
                self::assertTrue($isEscaped || $isLayoutContent, basename($file) . ': unescaped output "' . $expression . '"');
            }
            // Inline code violates the CSP; external scripts from 'self' (<script src="...">) are allowed since step 3.
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=|<script\b(?![^>]*\ssrc\s*=)|\son[a-z]+\s*=/i', $source, basename($file) . ': inline style/script violates the CSP');
        }
    }

    /** T-SEC-06: security headers on every kind of response. */
    public function testSecurityHeadersAreSetOnAllResponses(): void
    {
        $app = new TestApp();
        $responses = [
            'login page' => $app->request('GET', '/login'),
            'redirect' => $app->request('GET', '/'),
            'not found' => $app->request('GET', '/nope'),
            'forbidden' => $app->request('POST', '/login'),
            'cron 403' => $app->kernel->handleCron(\App\Http\Request::create('GET', '/cron.php')),
        ];

        foreach ($responses as $name => $response) {
            self::assertSame(
                "default-src 'self'; img-src 'self' data: https://tile.openstreetmap.org; script-src 'self'; style-src 'self'; "
                . "connect-src 'self' http://127.0.0.1:8111; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
                $response->header('Content-Security-Policy'),
                $name,
            );
            self::assertSame('nosniff', $response->header('X-Content-Type-Options'), $name);
            self::assertSame('strict-origin-when-cross-origin', $response->header('Referrer-Policy'), $name);
            self::assertStringStartsWith('max-age=', (string) $response->header('Strict-Transport-Security'), $name);
            self::assertSame('no-store', $response->header('Cache-Control'), $name);
        }
        self::assertStringContainsString("frame-ancestors 'none'", SecurityHeaders::CSP);
    }

    public function testCspHasNoUnsafeDirectives(): void
    {
        self::assertStringNotContainsString('unsafe', SecurityHeaders::CSP);
        self::assertStringNotContainsString('*', SecurityHeaders::CSP);
    }

    /** T-SEC-07: cron.php rejects a missing/wrong token with 403 and an empty body. */
    public function testCronRejectsMissingOrWrongToken(): void
    {
        $app = new TestApp();
        $requests = [
            [],
            ['t' => ''],
            ['t' => 'wrong'],
            ['t' => TestConfig::FEED_TOKEN],
            ['t' => substr(TestConfig::CRON_TOKEN, 0, 63)],
            ['t' => TestConfig::CRON_TOKEN . 'x'],
            ['t' => [TestConfig::CRON_TOKEN]],
        ];

        foreach ($requests as $query) {
            $response = $app->kernel->handleCron(\App\Http\Request::create('GET', '/cron.php', $query));
            self::assertSame(403, $response->status, json_encode($query, JSON_THROW_ON_ERROR));
            self::assertSame('', $response->body);
        }
    }

    public function testCronAcceptsCorrectTokenWithNoContent(): void
    {
        $app = new TestApp();

        $response = $app->kernel->handleCron(\App\Http\Request::create('GET', '/cron.php', ['t' => TestConfig::CRON_TOKEN]));

        self::assertSame(204, $response->status);
        self::assertSame('', $response->body);
    }

    public function testCronComparesTokenWithHashEquals(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/App/Kernel.php');

        self::assertStringContainsString("hash_equals(\$this->container->get(Config::class)->string('cron.token')", $source);
        self::assertStringContainsString("hash_equals(\$this->container->get(Config::class)->string('feed.token')", $source);
    }

    /** T-SEC-08: feed.php with a wrong token yields 404. */
    public function testFeedWithWrongTokenIsNotFound(): void
    {
        $app = new TestApp();

        foreach ([[], ['t' => 'wrong'], ['t' => TestConfig::CRON_TOKEN]] as $query) {
            $response = $app->kernel->handleFeed(\App\Http\Request::create('GET', '/feed.php', $query));
            self::assertSame(404, $response->status);
            self::assertSame('', $response->body);
        }
    }

    /**
     * T-SEC-09: anonymous access to protected routes redirects to /login (401 JSON below /api/).
     *
     * @return array<string,array{string,string}>
     */
    public static function protectedRoutes(): array
    {
        $router = new Router();
        \App\App\Kernel::registerRoutes($router);

        $cases = [];
        foreach ($router->routes() as $route) {
            // /api/* answers 401 JSON (see testAnonymousAccessBelowApiGetsJson401); everything else redirects.
            if (!$route->public && !str_starts_with($route->pattern, '/api/')) {
                $cases[$route->method . ' ' . $route->pattern] = [$route->method, str_replace('{id}', '1', $route->pattern)];
            }
        }

        return $cases;
    }

    #[DataProvider('protectedRoutes')]
    public function testAnonymousUsersAreRedirectedToLogin(string $method, string $path): void
    {
        $app = new TestApp();

        $response = $app->request($method, $path);

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->header('Location'));
    }

    public function testAnonymousAccessBelowApiGetsJson401(): void
    {
        $app = new TestApp();
        $app->kernel->router()->get('/api/ping', static fn () => Response::json(['ok' => true]));

        $response = $app->request('GET', '/api/ping');

        self::assertSame(401, $response->status);
        self::assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
    }

    public function testLoginPageIsPublicAndRedirectsWhenAlreadyLoggedIn(): void
    {
        $app = new TestApp();
        $page = $app->request('GET', '/login');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('name="_csrf"', $page->body);
        self::assertStringContainsString('type="password"', $page->body);

        $app->login();
        self::assertSame(303, $app->request('GET', '/login')->status);
    }

    /** T-SEC-10: the cron token never reaches the log (t=***). */
    public function testCronTokenIsMaskedInLogs(): void
    {
        $app = new TestApp();

        $app->kernel->handleCron(\App\Http\Request::create('GET', '/cron.php', ['t' => TestConfig::CRON_TOKEN]));
        $app->kernel->handleCron(\App\Http\Request::create('GET', '/cron.php', ['t' => 'wrongtoken123']));

        $log = (string) file_get_contents($app->logFile());
        self::assertStringContainsString('t=***', $log);
        self::assertStringNotContainsString(TestConfig::CRON_TOKEN, $log);
        self::assertStringNotContainsString('wrongtoken123', $log);
    }

    public function testLoggerRedactsSecretsInContext(): void
    {
        $app = new TestApp();

        $app->logger()->info('event https://example.test/x?a=1&t=SECRETTOKEN&b=2', [
            'password' => 'hunter2',
            'csrf_token' => 'abc',
            'nested' => ['api_secret' => 'zzz', 'url' => 'https://h/cron.php?t=ANOTHER'],
            'run_id' => 12,
        ]);

        $log = (string) file_get_contents($app->logFile());
        foreach (['SECRETTOKEN', 'hunter2', 'abc"', 'zzz', 'ANOTHER'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        self::assertStringContainsString('"run_id":12', $log);
        self::assertStringContainsString('t=***&b=2', $log);
    }

    public function testUnexpectedExceptionsBecomeGenericErrorPageAndAreLogged(): void
    {
        $app = new TestApp();
        $app->login();
        $app->kernel->router()->get('/boom', static function (): Response {
            throw new \RuntimeException('database password is hunter2');
        });

        $response = $app->request('GET', '/boom');

        self::assertSame(500, $response->status);
        self::assertStringNotContainsString('hunter2', $response->body);
        self::assertStringContainsString('interner Fehler', $response->body);
        self::assertStringContainsString('database password', (string) file_get_contents($app->logFile()));
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
    }

    public function testRedirectsToExternalTargetsAreRefused(): void
    {
        foreach (['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)'] as $target) {
            try {
                Response::redirect($target);
                self::fail('Redirect to ' . $target . ' must be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testResponseRejectsHeaderInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Response())->withHeader('X-Test', "a\r\nSet-Cookie: x=y");
    }

    public function testForwardedForHeaderIsNotTrustedForThrottling(): void
    {
        $app = new TestApp();
        for ($i = 0; $i < 5; $i++) {
            $app->request('POST', '/login', [], ['password' => 'wrong', '_csrf' => $app->csrfToken()], ['X-Forwarded-For' => '10.0.0.' . $i]);
        }

        $blocked = $app->request('POST', '/login', [], ['password' => 'wrong', '_csrf' => $app->csrfToken()], ['X-Forwarded-For' => '10.9.9.9']);

        self::assertSame(429, $blocked->status);
    }

    private function isLoggedIn(TestApp $app): bool
    {
        return $app->session->get('auth_ok') === true;
    }

    /** @return list<string> */
    private function templateFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        self::assertNotEmpty($files);

        return $files;
    }
}
