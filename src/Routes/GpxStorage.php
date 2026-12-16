<?php

declare(strict_types=1);

namespace App\Routes;

use InvalidArgumentException;
use RuntimeException;

/**
 * Original GPX files under data/gpx/<route_id>/<sha256>.gpx (SPECIFICATION section 4.2).
 * The path is built from the numeric route id and the content hash only, never from user input.
 */
final class GpxStorage
{
    private const RELATIVE_PATH = '#^gpx/[1-9][0-9]*/[0-9a-f]{64}\.gpx$#';

    private readonly string $dataDir;

    public function __construct(string $dataDir)
    {
        $this->dataDir = rtrim($dataDir, '/\\');
    }

    /** @return string path relative to data/, as stored in routes.gpx_path */
    public function store(int $routeId, string $sha256, string $content): string
    {
        if ($routeId < 1 || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || hash('sha256', $content) !== $sha256) {
            throw new InvalidArgumentException('Invalid GPX storage arguments.');
        }
        $relative = 'gpx/' . $routeId . '/' . $sha256 . '.gpx';
        $directory = $this->dataDir . '/gpx/' . $routeId;
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create GPX directory.');
        }

        $target = $directory . '/' . $sha256 . '.gpx';
        $temporary = $target . '.tmp';
        if (file_put_contents($temporary, $content) !== strlen($content)) {
            throw new RuntimeException('Cannot write GPX file.');
        }
        if (!rename($temporary, $target)) {
            unlink($temporary);
            throw new RuntimeException('Cannot move GPX file into place.');
        }

        return $relative;
    }

    /** Original bytes, or null if the stored path is malformed or the file is missing. */
    public function read(string $relativePath): ?string
    {
        if (preg_match(self::RELATIVE_PATH, $relativePath) !== 1) {
            return null;
        }
        $file = $this->dataDir . '/' . $relativePath;
        if (!is_file($file)) {
            return null;
        }
        $content = file_get_contents($file);

        return $content === false ? null : $content;
    }

    /** Remove data/gpx/<route_id>/ including its files. */
    public function deleteRoute(int $routeId): void
    {
        if ($routeId < 1) {
            throw new InvalidArgumentException('Invalid route id.');
        }
        $directory = $this->dataDir . '/gpx/' . $routeId;
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file($directory . '/' . $entry)) {
                unlink($directory . '/' . $entry);
            }
        }
        rmdir($directory);
    }
}
