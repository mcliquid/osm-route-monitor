<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Storage format for timestamps (ADR-17): UTC, ISO 8601, "Y-m-d\TH:i:s\Z".
 */
final class Time
{
    public const FORMAT = 'Y-m-d\TH:i:s\Z';

    public static function iso(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::FORMAT);
    }

    public static function parse(string $iso): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(self::FORMAT, $iso, new DateTimeZone('UTC'));
        if ($parsed === false) {
            throw new \InvalidArgumentException('Invalid ISO timestamp: ' . $iso);
        }

        return $parsed;
    }

    /** Monotonic-friendly epoch seconds including fractional part (AUDIT-019). */
    public static function epochSeconds(DateTimeInterface $time): float
    {
        return (float) $time->format('U.u');
    }
}
