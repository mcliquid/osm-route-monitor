<?php

declare(strict_types=1);

namespace App\Net;

use App\Repository\ProviderStateRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Sleeper;
use App\Support\Time;
use DateTimeImmutable;

/**
 * The only way for application code to reach an external service (AGENTS.md hard rule 3).
 *
 * Before every request: daily limit, circuit breaker / backoff window, minimum pause between two requests
 * to the same provider (only if the pause fits into the remaining time budget of the slice).
 * After every request: usage counters, provider state (failure counting) and a log line.
 *
 * Requests are strictly sequential; there is no parallel API on purpose.
 */
final class PoliteHttp
{
    private ?DateTimeImmutable $deadline = null;

    public function __construct(
        private readonly HttpClient $client,
        private readonly UsageLimiter $limiter,
        private readonly CircuitBreaker $breaker,
        private readonly ProviderStateRepository $state,
        private readonly Clock $clock,
        private readonly Sleeper $sleeper,
        private readonly Logger $logger,
        private readonly NetPolicy $policy,
        private readonly string $userAgent,
    ) {
    }

    /** "OSM-Route-Monitor/<version> (+<contact_url>)" */
    public static function userAgent(string $version, string $contactUrl): string
    {
        return 'OSM-Route-Monitor/' . $version . ' (+' . $contactUrl . ')';
    }

    /**
     * End of the current work slice. A pause that would run past it raises BudgetExceeded instead of sleeping,
     * and the HTTP timeout is capped to the remaining budget plus 30 seconds (SPECIFICATION section 9).
     * The JobRunner sets this at the start of each slice and clears it afterwards.
     */
    public function setDeadline(?DateTimeImmutable $deadline): void
    {
        $this->deadline = $deadline;
    }

    /**
     * @param string $provider rate-limit scope (NetPolicy::BROUTER, OVERPASS, OSM_API)
     * @param string $usageKey daily limit bucket ("brouter", "brouter_probe", "overpass", "osm_api")
     * @param array<string,string> $headers
     * @throws LimitReached
     * @throws CircuitOpen
     * @throws BudgetExceeded
     * @throws NetworkException
     */
    public function request(
        string $provider,
        string $usageKey,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeoutS = 30,
    ): HttpResponse {
        $this->limiter->assertAllowed($usageKey);
        $this->breaker->assertClosed($provider);
        $this->pause($provider);
        $this->assertWithinDeadline();

        $timeoutS = $this->cappedTimeout($timeoutS);
        // curl negotiates and decodes gzip itself (CURLOPT_ENCODING), so no manual Accept-Encoding header is needed.
        $headers = ['User-Agent' => $this->userAgent] + $headers;

        // Counted and timestamped before the request: a PHP timeout mid-request must not grant extra requests.
        $startedAt = $this->clock->now();
        $this->limiter->recordAttempt($usageKey);
        $this->state->touch($provider, $startedAt);

        try {
            $response = $this->client->request($method, $url, $headers, $body, $timeoutS);
        } catch (NetworkException $e) {
            $this->limiter->recordResult($usageKey, 0, true);
            $this->breaker->recordFailure($provider, 'network: ' . $e->getMessage());
            $this->log($provider, $method, $url, null, $startedAt, 0, $e->getMessage());
            $this->state->touchFinished($provider, $this->clock->now());

            throw $e;
        }

        $status = $response->status;
        $isError = $status === 403 || $status === 429 || $status >= 500;
        $this->limiter->recordResult($usageKey, $response->bytes(), $isError);
        $this->log($provider, $method, $url, $status, $startedAt, $response->bytes(), null);
        $this->state->touchFinished($provider, $this->clock->now());

        if ($status === 403) {
            $this->breaker->recordBlocked($provider, 'HTTP 403');
        } elseif ($status === 429) {
            $retryAfter = RetryAfter::seconds($response->header('retry-after'), $this->clock->now(), $this->policy->retryAfterCapS);
            $this->breaker->recordFailure($provider, 'HTTP 429', $retryAfter, true);
        } elseif ($status === 503 && $response->header('retry-after') !== null && $response->header('retry-after') !== '') {
            $retryAfter = RetryAfter::seconds($response->header('retry-after'), $this->clock->now(), $this->policy->retryAfterCapS);
            $this->breaker->recordFailure($provider, 'HTTP 503', $retryAfter, true);
        } elseif ($status >= 500) {
            $this->breaker->recordFailure($provider, 'HTTP ' . $status);
        } elseif ($usageKey !== 'brouter') {
            $this->breaker->recordSuccess($provider);
        }

        return $response;
    }

    /** After a semantically valid BRouter route body was parsed (AUDIT-011). */
    public function confirmSuccess(string $provider): void
    {
        $this->breaker->recordSuccess($provider);
    }

    /** Invalid HTTP 200 body: treat as provider failure (AUDIT-011). */
    public function recordSemanticFailure(string $provider, string $reason): void
    {
        $this->breaker->recordFailure($provider, $reason);
    }

    /** @throws BudgetExceeded */
    private function pause(string $provider): void
    {
        $pauseS = $this->policy->pauseS[$provider] ?? 0;
        $providerState = $this->state->get($provider);
        $last = $providerState->lastRequestFinishedAt ?? $providerState->lastRequestAt;
        $lastSubsec = $providerState->lastRequestFinishedAt !== null
            ? $providerState->lastRequestFinishedSubsec
            : $providerState->lastRequestSubsec;
        if ($pauseS <= 0 || $last === null) {
            return;
        }

        $now = $this->clock->now();
        $elapsed = Time::epochSeconds($now) - (Time::epochSeconds($last) + $lastSubsec / 1_000_000);
        $waitS = (float) $pauseS - $elapsed;
        if ($waitS <= 0.0) {
            return;
        }
        if ($this->deadline !== null && Time::epochSeconds($now) + $waitS > Time::epochSeconds($this->deadline)) {
            throw new BudgetExceeded('The ' . (int) ceil($waitS) . ' s pause for ' . $provider . ' does not fit into the remaining time budget.');
        }
        $this->sleeper->sleep($waitS);
        if ($this->deadline !== null && Time::epochSeconds($this->clock->now()) >= Time::epochSeconds($this->deadline)) {
            throw new BudgetExceeded('Time budget exhausted after provider pause.');
        }
    }

    /** @throws BudgetExceeded */
    private function assertWithinDeadline(): void
    {
        if ($this->deadline === null) {
            return;
        }
        if (Time::epochSeconds($this->clock->now()) >= Time::epochSeconds($this->deadline)) {
            throw new BudgetExceeded('Time budget exhausted before HTTP request.');
        }
    }

    private function cappedTimeout(int $timeoutS): int
    {
        if ($this->deadline === null) {
            return $timeoutS;
        }
        $left = Time::epochSeconds($this->deadline) - Time::epochSeconds($this->clock->now());
        $reserve = 2.0;

        return max(1, (int) min($timeoutS, floor(max(0.0, $left - $reserve))));
    }

    private function log(string $provider, string $method, string $url, ?int $status, DateTimeImmutable $startedAt, int $bytes, ?string $error): void
    {
        $durationMs = max(0, (int) round(((float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u')) * 1000));
        $this->logger->info('http request', [
            'provider' => $provider,
            'method' => $method,
            'host' => parse_url($url, PHP_URL_HOST),
            // Query strings are never logged (they carry coordinates or ids, and may carry tokens).
            'path' => parse_url($url, PHP_URL_PATH),
            'status' => $status,
            'duration_ms' => $durationMs,
            'bytes' => $bytes,
            'error' => $error,
        ]);
    }
}
