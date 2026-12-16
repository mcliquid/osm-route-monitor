<?php

declare(strict_types=1);

namespace App\App;

use RuntimeException;

/**
 * The configuration is missing or invalid. The message names keys and rules only, never values of secrets.
 */
final class ConfigException extends RuntimeException
{
}
