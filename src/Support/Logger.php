<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * JSON-lines logger (SPECIFICATION §14): one line per event in data/logs/app-YYYY-MM.log.
 *
 * Secrets never reach the log: sensitive context keys are redacted and the value of
 * a "t=" query parameter in any string is masked. Logging never throws.
 */
final class Logger
{
    private const LEVELS = ['debug' => 100, 'info' => 200, 'warning' => 300, 'error' => 400];

    private const SENSITIVE_KEY = '/pass|token|secret|csrf|authorization|cookie|session/i';

    /**
     * @param string|null $directory null disables file output (tests, early boot)
     */
    public function __construct(
        private readonly ?string $directory,
        private readonly Clock $clock,
        private readonly string $minLevel = 'info',
    ) {
        if (!isset(self::LEVELS[$minLevel])) {
            throw new \InvalidArgumentException('Unknown log level: ' . $minLevel);
        }
    }

    public static function null(Clock $clock): self
    {
        return new self(null, $clock);
    }

    /** Mask the cron/feed token in URLs or query strings. */
    public static function maskUrl(string $text): string
    {
        return (string) preg_replace('/([?&;]t=)[^&#\s"\']*/', '$1***', $text);
    }

    /** @param array<string,mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public function exception(string $message, Throwable $e, array $context = []): void
    {
        $this->log('error', $message, $context + [
            'exception' => $e::class,
            'error' => $e->getMessage(),
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
        ]);
    }

    /** @param array<string,mixed> $context */
    private function log(string $level, string $message, array $context): void
    {
        if ($this->directory === null || self::LEVELS[$level] < self::LEVELS[$this->minLevel]) {
            return;
        }

        try {
            $now = $this->clock->now();
            $line = json_encode([
                'ts' => Time::iso($now),
                'level' => $level,
                'msg' => self::maskUrl($message),
                'ctx' => $this->sanitize($context),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($line === false) {
                return;
            }
            if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
                error_log('OSM Route Monitor: cannot create log directory');

                return;
            }
            $file = $this->directory . '/app-' . $now->format('Y-m') . '.log';
            file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable $e) {
            error_log('OSM Route Monitor: logging failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<array-key,mixed> $context
     * @return array<array-key,mixed>
     */
    private function sanitize(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                $out[$key] = '***';
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitize($value);
            } elseif (is_string($value)) {
                $out[$key] = self::maskUrl($value);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $out[$key] = get_debug_type($value);
            }
        }

        return $out;
    }
}
