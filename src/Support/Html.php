<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Stringable;

final class Html
{
    /**
     * Escape a scalar, Stringable or null for HTML output (text and attribute context).
     */
    public static function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (!is_scalar($value) && !$value instanceof Stringable) {
            throw new InvalidArgumentException('Cannot escape a value of type ' . get_debug_type($value));
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
