<?php

declare(strict_types=1);

namespace App\App;

/**
 * Immutable, validated configuration (SPECIFICATION section 3).
 *
 * The defaults come from config/config.example.php. config/config.php overrides them: nested
 * groups are merged key by key, lists (e.g. schedule.technical_retry_hours) are replaced as a whole.
 */
final class Config
{
    /** @param array<string,mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * @throws ConfigException if the file is missing, unreadable or invalid
     */
    public static function load(string $configPath, ?string $examplePath = null, ?string $versionPath = null): self
    {
        if (!is_file($configPath)) {
            throw new ConfigException(
                'config/config.php fehlt. Bitte config/config.example.php nach config/config.php kopieren und ausfüllen.',
            );
        }

        return self::fromArray(self::requireArray($configPath), $examplePath, $versionPath);
    }

    /**
     * @param array<string,mixed> $overrides
     * @throws ConfigException
     */
    public static function fromArray(array $overrides, ?string $examplePath = null, ?string $versionPath = null): self
    {
        $root = dirname(__DIR__, 2);
        $defaults = self::requireArray($examplePath ?? $root . '/config/config.example.php');
        $merged = self::merge($defaults, $overrides);

        $version = $merged['app']['version'] ?? null;
        if (is_array($merged['app'] ?? null) && ($version === null || $version === '')) {
            $file = $versionPath ?? $root . '/src/version.php';
            $fromFile = is_file($file) ? require $file : null;
            $merged['app']['version'] = is_string($fromFile) ? $fromFile : 'unknown';
        }

        $errors = ConfigValidator::validate($defaults, $merged);
        if ($errors !== []) {
            throw new ConfigException("Ungültige Konfiguration:\n- " . implode("\n- ", $errors));
        }

        return new self($merged);
    }

    /** Dotted lookup, e.g. get('net.pause_s.brouter'). */
    public function get(string $key): mixed
    {
        $node = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                throw new ConfigException("Unbekannter Konfigurationsschlüssel '{$key}'.");
            }
            $node = $node[$part];
        }

        return $node;
    }

    public function string(string $key): string
    {
        $value = $this->get($key);
        if (!is_string($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist kein Text.");
        }

        return $value;
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->get($key);
        if ($value !== null && !is_string($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist kein Text.");
        }

        return $value;
    }

    public function int(string $key): int
    {
        $value = $this->get($key);
        if (!is_int($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist keine ganze Zahl.");
        }

        return $value;
    }

    public function float(string $key): float
    {
        $value = $this->get($key);
        if (!is_int($value) && !is_float($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist keine Zahl.");
        }

        return (float) $value;
    }

    public function bool(string $key): bool
    {
        $value = $this->get($key);
        if (!is_bool($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist kein Wahrheitswert.");
        }

        return $value;
    }

    /** @return array<array-key,mixed> */
    public function array(string $key): array
    {
        $value = $this->get($key);
        if (!is_array($value)) {
            throw new ConfigException("Konfigurationsschlüssel '{$key}' ist keine Liste/Gruppe.");
        }

        return $value;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** @return array<string,mixed> */
    private static function requireArray(string $path): array
    {
        if (!is_file($path)) {
            throw new ConfigException('Konfigurationsdatei nicht gefunden: ' . basename($path));
        }
        $value = (static fn (string $file): mixed => require $file)($path);
        if (!is_array($value)) {
            throw new ConfigException(basename($path) . ' muss ein Array zurückgeben (return [...];).');
        }

        /** @var array<string,mixed> $value */
        return $value;
    }

    /**
     * @param array<string,mixed> $defaults
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private static function merge(array $defaults, array $overrides): array
    {
        $result = $defaults;
        foreach ($overrides as $key => $value) {
            $default = $defaults[$key] ?? null;
            if (
                is_array($value) && is_array($default)
                && !array_is_list($default)
                && ($value === [] || !array_is_list($value))
            ) {
                /** @var array<string,mixed> $default */
                /** @var array<string,mixed> $value */
                $result[$key] = self::merge($default, $value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
