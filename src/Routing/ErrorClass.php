<?php

declare(strict_types=1);

namespace App\Routing;

/**
 * Error classes of SPECIFICATION section 10.1.
 * Only ROUTING_FAILURE is a statement about the OSM data; everything else is technical (AGENTS.md rule 7).
 */
enum ErrorClass: string
{
    case NETWORK = 'NETWORK';
    case HTTP_429 = 'HTTP_429';
    case HTTP_5XX = 'HTTP_5XX';
    case HTTP_403 = 'HTTP_403';
    case ENGINE_TIMEOUT = 'ENGINE_TIMEOUT';
    case ROUTING_FAILURE = 'ROUTING_FAILURE';
    case INVALID_RESPONSE = 'INVALID_RESPONSE';
    case HTTP_4XX_OTHER = 'HTTP_4XX_OTHER';
    case LIMIT_REACHED = 'LIMIT_REACHED';
    case CIRCUIT_OPEN = 'CIRCUIT_OPEN';

    /** True only for the one class that may produce a user-visible finding ("routing_failure"). */
    public function createsFinding(): bool
    {
        return $this === self::ROUTING_FAILURE;
    }

    /** Transient errors are retried later with backoff and never change findings. */
    public function isTransient(): bool
    {
        return $this !== self::ROUTING_FAILURE;
    }

    /** Errors for which the job layer must not retry at all within the same run (403 = blocked). */
    public function isFatalForProvider(): bool
    {
        return $this === self::HTTP_403;
    }
}
