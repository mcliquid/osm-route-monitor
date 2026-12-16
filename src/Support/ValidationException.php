<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Invalid user input. The message is German, safe to show to the user and never contains raw input.
 */
final class ValidationException extends RuntimeException
{
}
