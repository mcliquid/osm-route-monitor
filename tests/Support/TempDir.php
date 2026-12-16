<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Creates a unique temporary directory and removes it recursively.
 */
final class TempDir
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'orm-test-' . bin2hex(random_bytes(6));
        mkdir($this->path, 0777, true);
    }

    public function remove(): void
    {
        self::removeRecursive($this->path);
    }

    private static function removeRecursive(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::removeRecursive($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
