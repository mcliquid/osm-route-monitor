<?php

declare(strict_types=1);

namespace App\Net;

use App\Repository\ProviderStateRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Sleeper;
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

            throw $e;
        }

        $status = $response->status;
        $isError = $status === 403 || $status === 429 || $status >= 500;
        $this->limiter->recordResult($usageKey, $response->bytes(), $isError);
        $this->log($provider, $method, $url, $status, $startedAt, $response->bytes(), null);

        if ($status === 403) {
            $this->breaker->recordBlocked($provider, 'HTTP 403');
        } elseif ($status === 429) {
            $retryAfter = RetryAfter::seconds($response->header('retry-after'), $this->clock->now(), $this->policy->retryAfterCapS);
            $this->breaker->recordFailure($provider, 'HTTP 429', $retryAfter, true);
        } elseif ($status >= 500) {
            $this->breaker->recordFailure($provider, 'HTTP ' . $status);
        } else {
            $this->breaker->recordSuccess($provider);
        }

        return $response;
    }

    /** @throws BudgetExceeded */
    private function pause(string $provider): void
    {
        $pauseS = $this->policy->pauseS[$provider] ?? 0;
        $last = $this->state->get($provider)->lastRequestAt;
        if ($pauseS <= 0 || $last === null) {
            return;
        }

        $now = $this->clock->now();
        $waitS = $pauseS - ($now->getTimestamp() - $last->getTimestamp());
        if ($waitS <= 0) {
            return;
        }
        if ($this->deadline !== null && $now->getTimestamp() + $waitS > $this->deadline->getTimestamp()) {
            throw new BudgetExceeded('The ' . $waitS . ' s pause for ' . $provider . ' does not fit into the remaining time budget.');
        }
        $this->sleeper->sleep((float) $waitS);
    }

    private function cappedTimeout(int $timeoutS): int
    {
        if ($this->deadline === null) {
            return $timeoutS;
        }
        $left = $this->deadline->getTimestamp() - $this->clock->now()->getTimestamp();

        return max(1, min($timeoutS, $left + 30));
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
