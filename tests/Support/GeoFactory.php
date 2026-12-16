<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Geo\LatLon;
use App\Geo\Projection;
use App\Geo\Resampler;
use App\Geo\Xy;

/**
 * Synthetic geometries and GPX documents for tests and for tests/fixtures/generate.php.
 * Shapes are built in metres around a fixed origin on Mallorca and resampled to 10 m.
 */
final class GeoFactory
{
    public const ORIGIN_LAT = 39.60;
    public const ORIGIN_LON = 2.90;

    public static function projection(): Projection
    {
        return new Projection(new LatLon(self::ORIGIN_LAT, self::ORIGIN_LON));
    }

    /**
     * @param list<array{0: float|int, 1: float|int}> $metres x (east), y (north)
     * @return list<LatLon>
     */
    public static function fromMetres(array $metres): array
    {
        $projection = self::projection();
        $points = [];
        foreach ($metres as [$x, $y]) {
            $points[] = $projection->toLatLon(new Xy((float) $x, (float) $y));
        }

        return $points;
    }

    /**
     * @param list<array{0: float|int, 1: float|int}> $metres
     * @return list<LatLon>
     */
    public static function dense(array $metres, float $stepM = 10.0): array
    {
        return Resampler::resample(self::fromMetres($metres), $stepM);
    }

    /** @return list<LatLon> straight west-east line */
    public static function line(float $lengthM, float $stepM = 10.0): array
    {
        return self::dense([[0, 0], [$lengthM, 0]], $stepM);
    }

    /** @return list<LatLon> closed circle, last point equals the first */
    public static function loop(float $circumferenceM, float $stepM = 10.0): array
    {
        $radius = $circumferenceM / (2 * M_PI);
        $metres = [];
        for ($i = 0; $i <= 4000; $i++) {
            $angle = 2 * M_PI * $i / 4000;
            $metres[] = [$radius * cos($angle) - $radius, $radius * sin($angle)];
        }
        $points = self::dense($metres, $stepM);
        $points[count($points) - 1] = $points[0];

        return $points;
    }

    /**
     * Figure eight (x = a sin t, y = b sin 2t). It starts at the rightmost point, so the two crossings at the
     * centre lie exactly at one quarter and three quarters of the length.
     *
     * @return list<LatLon>
     */
    public static function figureEight(float $a = 3000.0, float $b = 1600.0, float $stepM = 10.0): array
    {
        $metres = [];
        $n = 20000;
        for ($i = 0; $i <= $n; $i++) {
            $t = M_PI / 2 + 2 * M_PI * $i / $n;
            $metres[] = [$a * sin($t), $b * sin(2 * $t)];
        }

        return self::dense($metres, $stepM);
    }

    /** @return list<LatLon> out and back on exactly the same line */
    public static function outAndBack(float $oneWayM, float $stepM = 10.0): array
    {
        $out = self::dense([[0, 0], [$oneWayM, 0]], $stepM);
        $back = array_reverse($out);
        array_shift($back);

        return [...$out, ...$back];
    }

    /**
     * Straight approach, a block of switchbacks with legs 30 m apart (semicircle radius 15 m) and a straight exit.
     *
     * @return list<LatLon>
     */
    public static function hairpins(int $legs = 8, float $approachM = 2000.0, float $legLengthM = 500.0): array
    {
        $metres = [[0, 0], [$approachM, 0]];
        $x0 = $approachM;
        $x1 = $approachM + $legLengthM;
        for ($i = 0; $i < $legs; $i++) {
            $eastbound = $i % 2 === 0;
            $y = 30.0 * $i;
            $endX = $eastbound ? $x1 : $x0;
            $metres[] = [$endX, $y];
            if ($i < $legs - 1) {
                for ($k = 1; $k <= 24; $k++) {
                    $angle = M_PI * $k / 24;
                    $dx = 15.0 * sin($angle) * ($eastbound ? 1 : -1);
                    $metres[] = [$endX + $dx, $y + 15.0 - 15.0 * cos($angle)];
                }
            }
        }
        $lastY = 30.0 * ($legs - 1);
        $metres[] = [$x0 - $approachM, $lastY];

        return self::dense($metres, 10.0);
    }

    /** @return list<LatLon> 3 km line with one GPS spike 2 km to the north at the 1.5 km mark */
    public static function spike(): array
    {
        $points = self::line(3000.0);
        $index = 150;
        $metres = self::projection()->toXy($points[$index]);
        $points[$index] = self::projection()->toLatLon(new Xy($metres->x, $metres->y + 2000.0));

        return $points;
    }

    /**
     * @param list<list<LatLon>> $segments
     */
    public static function gpx11(array $segments, string $name = 'Test'): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<gpx version="1.1" creator="orm-tests" xmlns="http://www.topografix.com/GPX/1/1">' . "\n"
            . '  <trk>' . "\n    <name>" . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</name>\n";
        foreach ($segments as $segment) {
            $xml .= "    <trkseg>\n";
            foreach ($segment as $point) {
                $xml .= sprintf('      <trkpt lat="%.6F" lon="%.6F"/>' . "\n", $point->lat, $point->lon);
            }
            $xml .= "    </trkseg>\n";
        }

        return $xml . "  </trk>\n</gpx>\n";
    }

    /** @param list<LatLon> $points */
    public static function gpx10(array $points): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<gpx version="1.0" creator="orm-tests" xmlns="http://www.topografix.com/GPX/1/0">' . "\n"
            . "  <trk>\n    <trkseg>\n";
        foreach ($points as $point) {
            $xml .= sprintf('      <trkpt lat="%.6F" lon="%.6F"/>' . "\n", $point->lat, $point->lon);
        }

        return $xml . "    </trkseg>\n  </trk>\n</gpx>\n";
    }

    /** @param list<LatLon> $points */
    public static function gpxRouteOnly(array $points): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<gpx version="1.1" creator="orm-tests" xmlns="http://www.topografix.com/GPX/1/1">' . "\n"
            . "  <rte>\n    <name>Route</name>\n";
        foreach ($points as $point) {
            $xml .= sprintf('    <rtept lat="%.6F" lon="%.6F"/>' . "\n", $point->lat, $point->lon);
        }

        return $xml . "  </rte>\n</gpx>\n";
    }
}
