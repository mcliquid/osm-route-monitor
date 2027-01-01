<?php

declare(strict_types=1);

namespace App\Attribution;

/** JSON payload stored in findings.cause (format v1). */
final class CauseResult
{
    public const VERSION = 1;
    public const STATUS_OK = 'ok';
    public const STATUS_EMPTY = 'empty';
    public const STATUS_ERROR = 'error';
    public const STATUS_RUNNING = 'running';

    /**
     * @param array<string,mixed>|null $decoded
     */
    public static function isCurrent(?array $decoded, string $fingerprint): bool
    {
        if ($decoded === null) {
            return false;
        }
        if (($decoded['fingerprint'] ?? '') !== $fingerprint) {
            return false;
        }
        $status = $decoded['status'] ?? '';

        return in_array($status, [self::STATUS_OK, self::STATUS_EMPTY], true);
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function decode(?string $json): ?array
    {
        if ($json === null || trim($json) === '') {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function encode(array $data): string
    {
        $data['v'] = self::VERSION;

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}