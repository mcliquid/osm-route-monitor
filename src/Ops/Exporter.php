<?php

declare(strict_types=1);

namespace App\Ops;

use App\Repository\MaintenanceRepository;
use App\Repository\RouteRepository;
use App\Routes\GpxStorage;
use App\Support\Clock;
use App\Support\Time;
use RuntimeException;
use ZipArchive;

/**
 * ZIP export of the database snapshot and all GPX files (SPECIFICATION step 11).
 */
final class Exporter
{
    public function __construct(
        private readonly Clock $clock,
        private readonly MaintenanceRepository $maintenance,
        private readonly RouteRepository $routes,
        private readonly GpxStorage $gpx,
        private readonly string $dataDir,
    ) {
    }

    /** @return array{path:string,filename:string} temporary zip path and download name */
    public function export(): array
    {
        $tmpDir = rtrim($this->dataDir, '/\\') . DIRECTORY_SEPARATOR . 'tmp';
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
            throw new RuntimeException('Cannot create temp directory.');
        }
        $stamp = $this->clock->now()->format('Ymd\THis');
        $dbCopy = $tmpDir . DIRECTORY_SEPARATOR . 'export-' . $stamp . '.sqlite';
        $zipPath = $tmpDir . DIRECTORY_SEPARATOR . 'export-' . $stamp . '.zip';
        $this->maintenance->vacuumInto($dbCopy);

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            if (is_file($dbCopy)) {
                unlink($dbCopy);
            }
            throw new RuntimeException('Cannot create export ZIP.');
        }
        $zip->addFile($dbCopy, 'app.sqlite');
        $zip->addFromString('exported_at.txt', Time::iso($this->clock->now()) . "\n");
        foreach ([...$this->routes->listActive(), ...$this->routes->listDeleted()] as $route) {
            $content = $this->gpx->read($route->gpxPath);
            if ($content !== null) {
                $zip->addFromString('gpx/' . $route->id . '/' . basename($route->gpxPath), $content);
            }
        }
        $zip->close();
        if (is_file($dbCopy)) {
            unlink($dbCopy);
        }

        return ['path' => $zipPath, 'filename' => 'osm-route-monitor-' . $stamp . '.zip'];
    }
}
