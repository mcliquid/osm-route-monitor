<?php

declare(strict_types=1);

namespace App\Gpx;

use App\Geo\BoundingBox;
use App\Geo\Haversine;
use App\Geo\Simplifier;
use App\Geo\TrackCleaner;
use App\Support\ValidationException;

/**
 * Validates an uploaded GPX in the order of SPECIFICATION section 4.1 (first error wins) and derives the
 * values stored with the route. Step 1 of that section (upload error code) belongs to the controller.
 */
final class GpxValidator
{
    public const MIN_LENGTH_M = 1000.0;
    public const SEGMENT_GAP_WARNING_M = 500.0;
    public const SIMPLIFY_TOLERANCE_M = 2.0;

    public function __construct(
        private readonly GpxLimits $limits,
        private readonly GpxParser $parser = new GpxParser(),
    ) {
    }

    /**
     * @throws ValidationException with a German message
     */
    public function validate(string $content): GpxImport
    {
        $size = strlen($content);
        if ($size === 0) {
            throw new ValidationException('Die Datei ist leer.');
        }
        if ($size > $this->limits->maxBytes) {
            throw new ValidationException('Die Datei ist größer als erlaubt (maximal ' . self::megabytes($this->limits->maxBytes) . ' MB).');
        }

        $parsed = $this->parser->parse($content, $this->limits->maxPoints);

        $raw = $parsed->pointCount();
        if ($raw === 0) {
            throw new ValidationException('Die Datei enthält keine Track- oder Routenpunkte.');
        }
        if ($raw < 2) {
            throw new ValidationException('Die Datei enthält weniger als 2 Punkte.');
        }

        $warnings = [];
        $previousEnd = null;
        $segmentNo = 0;
        foreach ($parsed->segments as $segment) {
            $segmentNo++;
            if ($previousEnd !== null) {
                $gap = Haversine::distance($previousEnd, $segment[0]);
                if ($gap > self::SEGMENT_GAP_WARNING_M) {
                    $warnings[] = 'Zwischen Segment ' . ($segmentNo - 1) . ' und ' . $segmentNo . ' liegt eine Lücke von '
                        . number_format($gap, 0, ',', '.') . ' m. Die Segmente werden verbunden.';
                }
            }
            $previousEnd = $segment[count($segment) - 1];
        }

        $cleaned = TrackCleaner::clean($parsed->points());
        $points = $cleaned['points'];
        $length = Haversine::length($points);
        if ($length < self::MIN_LENGTH_M) {
            throw new ValidationException('Die Strecke ist kürzer als 1 km.');
        }
        if ($length > $this->limits->maxLengthM) {
            throw new ValidationException('Die Strecke ist länger als ' . number_format($this->limits->maxLengthM / 1000, 0, ',', '.') . ' km.');
        }
        if ($cleaned['removed_outliers'] > 0) {
            $warnings[] = $cleaned['removed_outliers'] . ' GPS-Ausreißer wurden entfernt.';
        }

        return new GpxImport(
            hash('sha256', $content),
            $points,
            Simplifier::douglasPeucker($points, self::SIMPLIFY_TOLERANCE_M),
            $length,
            Haversine::distance($points[0], $points[count($points) - 1]) <= $this->limits->loopToleranceM,
            BoundingBox::fromPoints($points),
            $warnings,
            $raw,
            $cleaned['removed_outliers'],
        );
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, ',', '.'), '0'), ',');
    }
}
