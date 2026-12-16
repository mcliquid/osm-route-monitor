<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Access to tests/fixtures.
 */
final class Fixtures
{
    public static function path(string $relative): string
    {
        return dirname(__DIR__) . '/fixtures/' . $relative;
    }

    public static function read(string $relative): string
    {
        $content = file_get_contents(self::path($relative));
        if ($content === false) {
            throw new \RuntimeException('Fixture not readable: ' . $relative);
        }

        return $content;
    }
}
