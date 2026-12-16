<?php

declare(strict_types=1);

namespace App\Job;

/**
 * Outcome of one job step: go on with the same run, leave this run for the rest of the slice, or end the slice.
 */
enum StepResult
{
    case CONTINUE;
    case YIELD;
    case STOP;
}
