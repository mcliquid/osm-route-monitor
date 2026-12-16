<?php

declare(strict_types=1);

namespace App\Finding;

use RuntimeException;

/**
 * A finding state change that SPECIFICATION section 7.3 does not allow. The message is German and shown in the UI (HTTP 409).
 */
final class InvalidTransition extends RuntimeException
{
}
