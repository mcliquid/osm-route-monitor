<?php

declare(strict_types=1);

namespace App\Job;

/** Fixed job limits (SCOPE_RESET sections 4.2–4.3). */
final class RunLimits
{
    public const MAX_RUN_HOURS = 72;

    public const LOCAL_STEP_ATTEMPTS = 3;

    /** Routing attempts per chunk (initial + one retry). */
    public const MAX_CHUNK_ATTEMPTS = 2;
}