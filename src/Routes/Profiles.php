<?php

declare(strict_types=1);

namespace App\Routes;

/**
 * Routing profiles selectable at upload. SPECIFICATION section 4.1 calls this a "config whitelist", but
 * section 3 defines no key for it, so the list lives here; routing.profile_default is always allowed.
 * Only these names ever reach a BRouter URL.
 */
final class Profiles
{
    public const ALLOWED = [
        'fastbike',
        'fastbike-lowtraffic',
        'fastbike-verylowtraffic',
        'trekking',
        'safety',
        'gravel',
    ];

    /** @return list<string> */
    public static function choices(string $default): array
    {
        return in_array($default, self::ALLOWED, true) ? self::ALLOWED : [...self::ALLOWED, $default];
    }
}
