<?php

declare(strict_types=1);

namespace App\Http;

use App\App\Config;
use App\Repository\LoginAttemptRepository;
use App\Support\Clock;
use App\Support\Time;

/**
 * Single-user authentication (ADR-15) with login throttling per IP hash.
 */
final class Auth
{
    /** Throttling window and lock duration in seconds (15 minutes). */
    public const WINDOW_S = 900;

    private const SESSION_KEY = 'auth_ok';

    public function __construct(
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Config $config,
        private readonly LoginAttemptRepository $attempts,
        private readonly Clock $clock,
    ) {
    }

    public function check(): bool
    {
        return $this->session->get(self::SESSION_KEY) === true;
    }

    public function attempt(string $password, string $ip): LoginResult
    {
        $now = $this->clock->now();
        $ipHash = hash('sha256', $ip . $this->config->string('auth.ip_hash_secret'));
        $since = Time::iso($now->modify('-' . self::WINDOW_S . ' seconds'));

        if ($this->attempts->countFailuresSince($ipHash, $since) >= $this->config->int('auth.login_max_failures')) {
            return LoginResult::Throttled;
        }

        $ok = password_verify($password, $this->config->string('auth.password_hash'));
        $this->attempts->record($ipHash, Time::iso($now), $ok);

        if (!$ok) {
            $this->attempts->purgeOlderThan(Time::iso($now->modify('-1 day')));

            return LoginResult::InvalidCredentials;
        }

        $this->session->regenerate();
        $this->csrf->rotate();
        $this->session->set(self::SESSION_KEY, true);

        return LoginResult::Success;
    }

    public function logout(): void
    {
        $this->session->destroy();
        $this->csrf->rotate();
    }
}
