<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\Clock;
use App\Support\Random;
use RuntimeException;

/**
 * Session wrapper. Production uses native PHP sessions; tests use the in-memory variant.
 * Cookie: Secure (unless plain-http dev), HttpOnly, SameSite=Strict. Idle timeout is enforced server side.
 */
final class Session
{
    public const NAME = 'ORMSESSID';

    /** @var array<string,mixed> */
    private array $data = [];

    private bool $started = false;

    private string $memoryId = '';

    private function __construct(
        private readonly Clock $clock,
        private readonly Random $random,
        private readonly int $idleSeconds,
        private readonly bool $native,
        private readonly bool $secureCookie,
        private readonly ?string $savePath,
    ) {
    }

    public static function native(Clock $clock, Random $random, int $idleSeconds, bool $secureCookie, ?string $savePath = null): self
    {
        return new self($clock, $random, $idleSeconds, true, $secureCookie, $savePath);
    }

    public static function inMemory(Clock $clock, Random $random, int $idleSeconds, bool $secureCookie = true): self
    {
        return new self($clock, $random, $idleSeconds, false, $secureCookie, null);
    }

    /**
     * @return array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}
     */
    public function cookieParams(): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $this->secureCookie,
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }

    /** Open the underlying session (idempotent). Accessors call this lazily. */
    public function start(): void
    {
        if ($this->started) {
            return;
        }

        if ($this->native) {
            $this->startNative();
        } else {
            $this->memoryId = bin2hex($this->random->bytes(16));
        }
        $this->started = true;
    }

    /**
     * Call once per request before any other access: enforces the idle timeout and records activity.
     * An expired session is emptied and gets a new ID.
     */
    public function beginRequest(): void
    {
        $this->start();

        $now = $this->clock->now()->getTimestamp();
        $last = $this->data['_last_activity'] ?? null;
        if (is_int($last) && $now - $last > $this->idleSeconds) {
            $this->data = [];
            $this->regenerate();
        }
        $this->data['_last_activity'] = $now;
    }

    public function id(): string
    {
        $this->start();

        return $this->native ? session_id() : $this->memoryId;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();

        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($this->data[$key]);
    }

    /** Issue a new session ID and drop the old one (call after login to prevent fixation). */
    public function regenerate(): void
    {
        $this->start();
        if ($this->native) {
            session_regenerate_id(true);
        } else {
            $this->memoryId = bin2hex($this->random->bytes(16));
        }
    }

    /** Forget all data and continue with a fresh session ID. */
    public function destroy(): void
    {
        $this->start();
        $this->data = [];
        if ($this->native) {
            $_SESSION = [];
        }
        $this->regenerate();
        $this->data['_last_activity'] = $this->clock->now()->getTimestamp();
    }

    private function startNative(): void
    {
        if ($this->savePath !== null && !is_dir($this->savePath) && !mkdir($this->savePath, 0700, true) && !is_dir($this->savePath)) {
            throw new RuntimeException('Cannot create session directory.');
        }
        if ($this->savePath !== null) {
            session_save_path($this->savePath);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) $this->idleSeconds);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_name(self::NAME);
        session_set_cookie_params($this->cookieParams());

        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new RuntimeException('Cannot start session.');
        }
        /** @var array<string,mixed> $session */
        $session = &$_SESSION;
        $this->data = &$session;
    }
}
