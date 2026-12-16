<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * Coarse identity of a deviation: kind group and reference interval rounded to 100 m.
 * Only a hint for humans and logs; matching to findings uses FindingMatcher (section 7.1).
 */
final class Fingerprint
{
    public static function group(string $kind): string
    {
        return $kind === 'detour' || $kind === 'geometry_shift' ? 'route' : $kind;
    }

    public static function of(string $kind, float $refFromM, float $refToM): string
    {
        return sha1(sprintf('%s|%d|%d', self::group($kind), (int) round($refFromM / 100), (int) round($refToM / 100)));
    }
}
