<?php

declare(strict_types=1);

namespace App\Net;

use App\Repository\ProviderStateRepository;
use App\Support\Clock;
use App\Support\Logger;
use DateInterval;
use DateTimeImmutable;

/**
 * Per-provider failure tracking (SPECIFICATION section 10.2): 429 backoff windows and the circuit breaker.
 *
 * - consecutive_failures >= circuit_failures opens the circuit for circuit_open_s. Every further failure
 *   (including the single probe request after the circuit expired) doubles the open time, up to 24 hours.
 * - A success resets everything.
 * - 403 opens the circuit for 24 hours at once and raises the "blocked_403" alert.
 *
 * The alert sink is called every time the circuit opens; it is the sink's job to send at most one mail
 * per type and 24 hours.
 */
final class CircuitBreaker
{
    public const MAX_OPEN_S = 86400;

    public function __construct(
        private readonly ProviderStateRepository $state,
        private readonly Clock $clock,
        private readonly Backoff $backoff,
        private readonly NetPolicy $policy,
        private readonly AlertSink $alerts,
        private readonly Logger $logger,
    ) {
    }

    /** @throws CircuitOpen */
    public function assertClosed(string $provider): void
    {
        $state = $this->state->get($provider);
        $now = $this->clock->now();

        if ($state->manualBlock) {
            throw new CircuitOpen($provider, $this->plus($now, self::MAX_OPEN_S * 365), 'blocked_403');
        }

        if ($state->circuitOpenUntil !== null && $state->circuitOpenUntil > $now) {
            throw new CircuitOpen($provider, $state->circuitOpenUntil, 'circuit');
        }
        if ($state->backoffUntil !== null && $state->backoffUntil > $now) {
            throw new CircuitOpen($provider, $state->backoffUntil, 'backoff');
        }
    }

    public function recordSuccess(string $provider): void
    {
        $this->state->recordSuccess($provider);
    }

    /**
     * @param int|null $retryAfterS value of a Retry-After header (already capped), only for 429 responses
     * @param bool $rateLimited true for HTTP 429: sets backoff_until = now + max(Retry-After, backoff)
     */
    public function recordFailure(string $provider, string $reason, ?int $retryAfterS = null, bool $rateLimited = false): void
    {
        $failures = $this->state->get($provider)->consecutiveFailures + 1;
        $now = $this->clock->now();

        $backoffUntil = null;
        if ($rateLimited) {
            $delay = max($retryAfterS ?? 0, $this->backoff->delaySeconds($failures));
            $backoffUntil = $this->plus($now, $delay);
        }

        $circuitUntil = null;
        if ($failures >= $this->policy->circuitFailures) {
            $steps = min($failures - $this->policy->circuitFailures, 20);
            $openS = min($this->policy->circuitOpenS * (2 ** $steps), self::MAX_OPEN_S);
            $circuitUntil = $this->plus($now, $openS);
        }

        $this->state->recordFailure($provider, $failures, $backoffUntil, $circuitUntil, $reason);

        if ($circuitUntil !== null) {
            $this->logger->warning('circuit opened', ['provider' => $provider, 'failures' => $failures, 'reason' => $reason]);
            if ($provider === NetPolicy::BROUTER) {
                $this->alerts->alert(
                    'circuit_open',
                    'Anbieter ' . $provider . ' wird bis ' . $circuitUntil->format('Y-m-d H:i') . ' UTC nicht mehr angefragt (letzter Fehler: ' . $reason . ').',
                );
            }
        }
    }

    /** HTTP 403: blocked until manual release via the UI (no automatic expiry). */
    public function recordBlocked(string $provider, string $reason): void
    {
        $this->state->recordManualBlock($provider, $reason);
        $this->logger->error('provider blocked (403)', ['provider' => $provider]);
        if ($provider === NetPolicy::BROUTER) {
            $this->alerts->alert(
                'blocked_403',
                'Möglicherweise gesperrt – User-Agent/Volumen prüfen (Anbieter ' . $provider . ', HTTP 403).',
            );
        }
    }

    private function plus(DateTimeImmutable $time, int $seconds): DateTimeImmutable
    {
        return $time->add(new DateInterval('PT' . max(0, $seconds) . 'S'));
    }
}
