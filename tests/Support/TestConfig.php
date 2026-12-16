<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\App\Config;

final class TestConfig
{
    public const PASSWORD = 'correct horse battery staple';
    public const CRON_TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    public const FEED_TOKEN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private static ?string $hash = null;

    /**
     * Minimal valid overrides (all required keys set).
     *
     * @return array<string,mixed>
     */
    public static function overrides(): array
    {
        self::$hash ??= password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);

        return [
            'app' => [
                'base_url' => 'https://orm.example.test',
                'contact_url' => 'mailto:admin@example.test',
            ],
            'auth' => [
                'password_hash' => self::$hash,
                'ip_hash_secret' => 'unit-test-ip-secret',
            ],
            'cron' => ['token' => self::CRON_TOKEN],
            'feed' => ['token' => self::FEED_TOKEN],
            'mail' => ['to' => 'admin@example.test', 'from' => 'orm@example.test'],
        ];
    }

    /**
     * @param array<string,mixed> $extra recursively merged over the minimal overrides
     */
    public static function create(array $extra = []): Config
    {
        return Config::fromArray(array_replace_recursive(self::overrides(), $extra));
    }
}
