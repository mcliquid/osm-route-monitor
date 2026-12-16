<?php

declare(strict_types=1);

namespace App\Net;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses the Retry-After response header (delay in seconds or HTTP date).
 */
final class RetryAfter
{
    /**
     * @return int|null seconds to wait (0 or more, capped), null if the header is missing or unparsable
     */
    public static function seconds(?string $header, DateTimeImmutable $now, int $capS): ?int
    {
        if ($header === null) {
            return null;
        }
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (preg_match('/^\d{1,10}$/', $header) === 1) {
            return min((int) $header, $capS);
        }

        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }

        return min(max(0, $date->getTimestamp() - $now->getTimestamp()), $capS);
    }
}
