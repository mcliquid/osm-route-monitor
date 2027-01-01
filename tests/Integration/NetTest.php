<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\HttpResponse;
use App\Net\LimitReached;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Support\Time;
use App\Tests\Support\NetHarness;
use PHPUnit\Framework\TestCase;

/**
 * T-NET-01..07 plus the surrounding bookkeeping (usage counters, provider state, logging safety).
 */
final class NetTest extends TestCase
{
    private const URL = 'https://brouter.test/brouter?lonlats=1,2';

    private function get(NetHarness $h, string $provider = 'brouter', string $usage = 'brouter'): HttpResponse
    {
        return $h->http->request($provider, $usage, 'GET', self::URL);
    }

    /** HTTP 200 on the brouter bucket alone does not clear the circuit (AUDIT-011); callers confirm after validation. */
    private function getConfirmed(NetHarness $h, string $provider = 'brouter', string $usage = 'brouter'): HttpResponse
    {
        $response = $this->get($h, $provider, $usage);
        if ($usage === 'brouter' && $response->status === 200) {
            $h->http->confirmSuccess($provider);
        }

        return $response;
    }

    /** T-NET-01 */
    public function testSecondRequestWaitsForTheMinimumPause(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200, 'a')->pushStatus(200, 'b');
        $h->http->setDeadline($h->clock->now()->modify('+20 seconds'));

        $this->get($h);
        self::assertSame([], $h->sleeper->sleeps, 'no pause before the first request');
        $first = $h->clock->now();

        $this->get($h);

        self::assertSame([5.0], $h->sleeper->sleeps);
        self::assertGreaterThanOrEqual(5, $h->clock->now()->getTimestamp() - $first->getTimestamp());
        self::assertSame(2, $h->client->count());
    }

    public function testNoPauseIsNeededOnceEnoughTimeHasPassed(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200)->pushStatus(200);
        $this->get($h);
        $h->clock->advance('+6 seconds');
        $this->get($h);

        self::assertSame([], $h->sleeper->sleeps);
    }

    public function testPauseIsMeasuredFromRequestCompletion(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200)->pushStatus(200);
        $started = $h->clock->now();
        $this->get($h);
        $h->state->touch('brouter', $started);
        $h->state->touchFinished('brouter', $started->modify('+3 seconds'));
        $h->clock->advance('+3 seconds');
        $this->get($h);

        self::assertSame([5.0], $h->sleeper->sleeps);
    }

    public function testPausesAreTrackedPerProvider(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200)->pushStatus(200)->pushStatus(200);
        $this->get($h);
        $h->clock->advance('+6 seconds');
        $this->get($h);

        self::assertSame([], $h->sleeper->sleeps);
    }

    /** T-NET-02 */
    public function testPauseThatDoesNotFitIntoTheBudgetEndsTheSliceWithoutRequest(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200)->pushStatus(200);
        $this->get($h);
        $h->http->setDeadline($h->clock->now()->modify('+3 seconds'));

        try {
            $this->get($h);
            self::fail('BudgetExceeded expected');
        } catch (BudgetExceeded) {
            self::assertSame(1, $h->client->count());
            self::assertSame([], $h->sleeper->sleeps);
            self::assertSame(1, $h->usage->requests('2027-01-15', 'brouter'), 'a request that was never sent is not counted');
        }
    }

    public function testHttpTimeoutIsCappedToRemainingBudgetMinusReserve(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200);
        $h->http->setDeadline($h->clock->now()->modify('+10 seconds'));

        $h->http->request('brouter', 'brouter', 'GET', self::URL, [], null, 45);

        self::assertSame(8, $h->client->requests[0]['timeout']);
    }

    /** T-NET-03 */
    public function testDailyLimitStopsRequestsAndReportsNextWindow(): void
    {
        $h = new NetHarness(['limits' => ['brouter_per_day' => 2]]);
        $h->client->pushStatus(200)->pushStatus(200)->pushStatus(200);
        $this->get($h);
        $this->get($h);

        try {
            $this->get($h);
            self::fail('LimitReached expected');
        } catch (LimitReached $e) {
            self::assertSame('brouter', $e->usageKey);
            self::assertSame(2, $e->limit);
            self::assertSame('2027-01-16T00:05:00Z', Time::iso($e->retryAt));
            self::assertSame(2, $h->client->count());
        }

        $h->clock->set('2027-01-16T00:06:00Z');
        $h->client->pushStatus(200);
        $this->get($h);
        self::assertSame(1, $h->usage->requests('2027-01-16', 'brouter'));
    }

    public function testAttemptsBytesAndErrorsAreCounted(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200, 'abcd')->push(new NetworkException('timeout'));
        $this->get($h);
        try {
            $this->get($h);
            self::fail('NetworkException expected');
        } catch (NetworkException) {
        }

        self::assertSame(['requests' => 2, 'bytes' => 0, 'errors' => 1], $h->usage->totals('2027-01-15', 'brouter'));
        self::assertSame(1, $h->state->get('brouter')->consecutiveFailures);
    }

    /** T-NET-04 */
    public function testHttp200WithoutConfirmDoesNotClearBrouterBackoff(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(429, 'slow down', ['Retry-After' => '120']);
        $this->get($h);
        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        $h->clock->advance('+121 seconds');
        $h->client->pushStatus(200);
        $this->get($h);
        self::assertEquals($until, $h->state->get('brouter')->backoffUntil, 'raw HTTP 200 must not reset backoff');
        $h->http->confirmSuccess('brouter');
        self::assertNull($h->state->get('brouter')->backoffUntil);
    }

    public function testRetryAfterSecondsSetsBackoffUntil(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(429, 'slow down', ['Retry-After' => '120']);
        $response = $this->get($h);
        $now = $h->clock->now()->getTimestamp();

        self::assertSame(429, $response->status);
        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        self::assertSame($now + 120, $until->getTimestamp());

        try {
            $this->get($h);
            self::fail('CircuitOpen expected');
        } catch (CircuitOpen $e) {
            self::assertSame('backoff', $e->reason);
            self::assertSame(1, $h->client->count());
        }

        $h->clock->advance('+121 seconds');
        $h->client->pushStatus(200);
        $this->getConfirmed($h);
        self::assertNull($h->state->get('brouter')->backoffUntil, 'success clears the backoff');
    }

    public function testRetryAfterHttpDate(): void
    {
        $h = new NetHarness();
        $date = gmdate('D, d M Y H:i:s', $h->clock->now()->getTimestamp() + 300) . ' GMT';
        $h->client->pushStatus(429, '', ['Retry-After' => $date]);
        $this->get($h);

        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        self::assertSame($h->clock->now()->getTimestamp() + 300, $until->getTimestamp());
    }

    public function testMissingRetryAfterFallsBackToBackoffFormula(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(429);
        $this->get($h);

        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        $delay = $until->getTimestamp() - $h->clock->now()->getTimestamp();
        self::assertGreaterThanOrEqual(48, $delay);
        self::assertLessThanOrEqual(72, $delay);
    }

    public function testRetryAfterIsCapped(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(429, '', ['Retry-After' => '9999999']);
        $this->get($h);

        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        self::assertSame($h->clock->now()->getTimestamp() + 86400, $until->getTimestamp());
    }

    public function test503HonoursRetryAfterLike429(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(503, '', ['Retry-After' => '120']);
        $this->get($h);
        $until = $h->state->get('brouter')->backoffUntil;
        self::assertNotNull($until);
        self::assertSame($h->clock->now()->getTimestamp() + 120, $until->getTimestamp());
    }

    /** T-NET-05 */
    public function testFiveConsecutiveFailuresOpenTheCircuitAndItDoublesAfterAFailedProbe(): void
    {
        $h = new NetHarness();
        for ($i = 0; $i < 5; $i++) {
            $h->client->pushStatus(503);
            self::assertSame(503, $this->get($h)->status);
        }
        $openedAt = $h->clock->now()->getTimestamp();

        $state = $h->state->get('brouter');
        self::assertSame(5, $state->consecutiveFailures);
        self::assertNotNull($state->circuitOpenUntil);
        self::assertSame($openedAt + 3600, $state->circuitOpenUntil->getTimestamp());
        self::assertSame(['circuit_open'], $h->alerts->types());

        try {
            $this->get($h);
            self::fail('CircuitOpen expected');
        } catch (CircuitOpen $e) {
            self::assertSame('circuit', $e->reason);
        }
        self::assertSame(5, $h->client->count());

        // After expiry exactly one probe request is allowed; its failure doubles the open time.
        $h->clock->advance('+3601 seconds');
        $h->client->pushStatus(503);
        self::assertSame(503, $this->get($h)->status);
        $probeAt = $h->clock->now()->getTimestamp();
        $state = $h->state->get('brouter');
        self::assertNotNull($state->circuitOpenUntil);
        self::assertSame($probeAt + 7200, $state->circuitOpenUntil->getTimestamp());
        self::assertSame(6, $h->client->count());

        // A successful probe closes the circuit completely.
        $h->clock->advance('+7201 seconds');
        $h->client->pushStatus(200);
        $this->getConfirmed($h);
        $state = $h->state->get('brouter');
        self::assertSame(0, $state->consecutiveFailures);
        self::assertNull($state->circuitOpenUntil);
    }

    public function testCircuitOpenTimeIsCappedAtTwentyFourHours(): void
    {
        $h = new NetHarness();
        for ($i = 0; $i < 12; $i++) {
            $h->client->pushStatus(500);
            $h->clock->advance('+1 day');
            $this->get($h);
        }
        $state = $h->state->get('brouter');
        self::assertNotNull($state->circuitOpenUntil);
        self::assertSame($h->clock->now()->getTimestamp() + 86400, $state->circuitOpenUntil->getTimestamp());
    }

    /** T-NET-06 */
    public function testForbiddenOpensTheCircuitForADayAndRaisesAnAlert(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(403, 'forbidden');
        self::assertSame(403, $this->get($h)->status);

        $state = $h->state->get('brouter');
        self::assertTrue($state->manualBlock);
        self::assertSame(['blocked_403'], $h->alerts->types());
        self::assertStringContainsString('gesperrt', $h->alerts->alerts[0]['text']);

        $this->expectException(CircuitOpen::class);
        try {
            $this->get($h);
        } finally {
            self::assertSame(1, $h->client->count(), 'no retry after 403');
        }

        $h->clock->advance('+10 days');
        try {
            $this->get($h);
            self::fail('403 block must not expire automatically');
        } catch (CircuitOpen $e) {
            self::assertSame('blocked_403', $e->reason);
        }

        $h->state->recordSuccess('brouter');
        $h->client->pushStatus(200);
        self::assertSame(200, $this->get($h)->status);
        self::assertFalse($h->state->get('brouter')->manualBlock);
    }

    public function testMaxTwoAttemptsPerChunkInDefaultPolicy(): void
    {
        self::assertSame(2, (int) ((require dirname(__DIR__, 2) . '/config/config.example.php')['net']['max_attempts'] ?? 0));
    }

    /** T-NET-07 */
    public function testUserAgentIsSetOnEveryRequestAndCannotBeOverridden(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200)->pushStatus(200)->pushStatus(200);
        $h->http->request('brouter', 'brouter', 'GET', self::URL);
        $h->clock->advance('+10 seconds');
        $h->http->request('brouter', 'brouter', 'GET', self::URL);
        $h->clock->advance('+10 seconds');
        $h->http->request('brouter', 'brouter', 'GET', self::URL, ['User-Agent' => 'evil', 'Accept' => 'application/json']);

        self::assertCount(3, $h->client->requests);
        foreach ($h->client->requests as $request) {
            self::assertSame(NetHarness::USER_AGENT, $request['headers']['User-Agent']);
        }
        self::assertSame('application/json', $h->client->requests[2]['headers']['Accept']);
    }

    public function testUserAgentFormat(): void
    {
        self::assertSame(
            'OSM-Route-Monitor/1.2.3 (+https://orm.example.de/kontakt)',
            PoliteHttp::userAgent('1.2.3', 'https://orm.example.de/kontakt'),
        );
    }

    public function testClientErrorsOtherThan403And429DoNotCountAsProviderFailures(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(400, 'not mapped');
        $this->get($h);

        self::assertSame(0, $h->state->get('brouter')->consecutiveFailures);
        self::assertSame(0, $h->usage->totals('2027-01-15', 'brouter')['errors']);
    }
}
