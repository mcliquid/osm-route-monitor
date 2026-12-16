<?php

declare(strict_types=1);

namespace App\Geo;

use InvalidArgumentException;

/**
 * Encoded Polyline codec with precision 6 (ADR-11). The JS counterpart is public/assets/js/polyline.js.
 */
final class Polyline
{
    private const FACTOR = 1000000;

    /** @param list<LatLon> $points */
    public static function encode(array $points): string
    {
        $out = '';
        $prevLat = 0;
        $prevLon = 0;
        foreach ($points as $point) {
            $lat = (int) round($point->lat * self::FACTOR);
            $lon = (int) round($point->lon * self::FACTOR);
            $out .= self::encodeValue($lat - $prevLat) . self::encodeValue($lon - $prevLon);
            $prevLat = $lat;
            $prevLon = $lon;
        }

        return $out;
    }

    /**
     * @return list<LatLon>
     * @throws InvalidArgumentException on malformed input
     */
    public static function decode(string $encoded): array
    {
        $points = [];
        $length = strlen($encoded);
        $index = 0;
        $lat = 0;
        $lon = 0;
        while ($index < $length) {
            $lat += self::decodeValue($encoded, $index, $length);
            $lon += self::decodeValue($encoded, $index, $length);
            $points[] = new LatLon($lat / self::FACTOR, $lon / self::FACTOR);
        }

        return $points;
    }

    private static function encodeValue(int $value): string
    {
        $value = $value < 0 ? ~($value << 1) : ($value << 1);
        $chunk = '';
        while ($value >= 0x20) {
            $chunk .= chr((0x20 | ($value & 0x1f)) + 63);
            $value >>= 5;
        }

        return $chunk . chr($value + 63);
    }

    private static function decodeValue(string $encoded, int &$index, int $length): int
    {
        $result = 0;
        $shift = 0;
        do {
            if ($index >= $length || $shift > 60) {
                throw new InvalidArgumentException('Malformed encoded polyline.');
            }
            $byte = ord($encoded[$index++]) - 63;
            if ($byte < 0 || $byte > 0x3f) {
                throw new InvalidArgumentException('Malformed encoded polyline.');
            }
            $result |= ($byte & 0x1f) << $shift;
            $shift += 5;
        } while ($byte >= 0x20);

        return ($result & 1) !== 0 ? ~($result >> 1) : ($result >> 1);
    }
}
