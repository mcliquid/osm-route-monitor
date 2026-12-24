<?php

declare(strict_types=1);

namespace App\Job;

/** Fixed job limits (SCOPE_RESET sections 4.2–4.3). */
final class RunLimits
{
    public const MAX_RUN_HOURS = 72;

    public const LOCAL_STEP_ATTEMPTS = 3;

    /** Automatic scheduled checks: at most once per week per route (SCOPE_RESET §4.3). */
    public const MIN_AUTOMATIC_INTERVAL_DAYS = 7;

    /** Routing attempts per chunk (initial + one retry). */
    public const MAX_CHUNK_ATTEMPTS = 2;
}