<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Repository\FindingRecord;

/** JSON payload stored in findings.cause (format v1). */
final class CauseResult
{
    public const VERSION = 1;
    public const STATUS_OK = 'ok';
    public const STATUS_EMPTY = 'empty';
    public const STATUS_ERROR = 'error';
    public const STATUS_RUNNING = 'running';

    public static function scopeKey(FindingRecord $finding, string $t1, string $t2): string
    {
        return hash('sha256', implode("\0", [
            $finding->fingerprint,
            $finding->refGeometry,
            $finding->curGeometry,
            $t1,
            $t2,
        ]));
    }

    /**
     * @param array<string,mixed>|null $decoded
     */
    public static function isCurrent(?array $decoded, string $scopeKey): bool
    {
        if ($decoded === null) {
            return false;
        }
        if (($decoded['scope_key'] ?? '') !== $scopeKey) {
            return false;
        }
        $status = $decoded['status'] ?? '';

        return in_array($status, [self::STATUS_OK, self::STATUS_EMPTY], true);
    }

    /**
     * @param array<string,mixed>|null $decoded
     */
    public static function canResumeRunning(?array $decoded, string $scopeKey): bool
    {
        return $decoded !== null
            && ($decoded['scope_key'] ?? '') === $scopeKey
            && ($decoded['status'] ?? '') === self::STATUS_RUNNING;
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