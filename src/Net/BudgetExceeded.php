<?php

declare(strict_types=1);

namespace App\Net;

use RuntimeException;

/**
 * The required pause between two requests does not fit into the remaining time budget of the slice.
 * The caller ends the slice; the work continues with the next cron call.
 */
final class BudgetExceeded extends RuntimeException
{
}
