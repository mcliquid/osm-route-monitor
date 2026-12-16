<?php

declare(strict_types=1);

namespace App\Repository;

use RuntimeException;

/**
 * The route already has a run in an active state (unique index uq_runs_active, T-DB-04).
 */
final class RunAlreadyActive extends RuntimeException
{
}
