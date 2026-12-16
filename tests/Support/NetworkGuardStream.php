<?php

declare(strict_types=1);

namespace App\Tests\Support;

use RuntimeException;

/**
 * Stream wrapper that refuses every operation. Registered for network protocols by NetworkGuard.
 */
final class NetworkGuardStream
{
    /** @var resource|null required by the stream wrapper protocol */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        throw new RuntimeException('Network access is forbidden in tests: ' . $path);
    }

    /** @return array<string,mixed>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        throw new RuntimeException('Network access is forbidden in tests: ' . $path);
    }
}
