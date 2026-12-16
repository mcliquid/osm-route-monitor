<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\BoundingBox;
use App\Geo\LatLon;

/**
 * Deep links of SPECIFICATION section 11.5. The server never calls these URLs.
 */
final class LinkBuilder
{
    public static function object(string $type, int $id): string
    {
        return 'https://www.openstreetmap.org/' . $type . '/' . $id;
    }

    public static function history(string $type, int $id): string
    {
        return self::object($type, $id) . '/history';
    }

    public static function changeset(int $id): string
    {
        return 'https://www.openstreetmap.org/changeset/' . $id;
    }

    public static function osmcha(int $id): string
    {
        return 'https://osmcha.org/changesets/' . $id;
    }

    public static function adiff(int $id): string
    {
        return 'https://adiffs.osmcha.org/changesets/' . $id . '.adiff';
    }

    /** @param list<string> $select e.g. ["w123","n45"] */
    public static function josmLoadAndZoom(BoundingBox $box, array $select = []): string
    {
        $url = sprintf(
            'http://127.0.0.1:8111/load_and_zoom?left=%s&right=%s&top=%s&bottom=%s',
            self::coord($box->minLon),
            self::coord($box->maxLon),
            self::coord($box->maxLat),
            self::coord($box->minLat),
        );
        if ($select !== []) {
            $url .= '&select=' . rawurlencode(implode(',', $select));
        }

        return $url;
    }

    public static function josmLoadObject(string $type, int $id): string
    {
        return 'http://127.0.0.1:8111/load_object?new_layer=false&objects=' . rawurlencode(substr($type, 0, 1) . $id);
    }

    public static function idEditor(LatLon $center): string
    {
        return sprintf('https://www.openstreetmap.org/edit?editor=id#map=17/%s/%s', self::coord($center->lat), self::coord($center->lon));
    }

    public static function osmMap(LatLon $center): string
    {
        return sprintf('https://www.openstreetmap.org/#map=17/%s/%s', self::coord($center->lat), self::coord($center->lon));
    }

    /**
     * @param list<LatLon> $points
     */
    public static function brouterWeb(array $points, string $profile, LatLon $center): string
    {
        $lonlats = [];
        foreach ($points as $p) {
            $lonlats[] = self::coord($p->lon) . ',' . self::coord($p->lat);
        }

        return sprintf(
            'https://brouter.de/brouter-web/#map=13/%s/%s/standard&lonlats=%s&profile=%s',
            self::coord($center->lat),
            self::coord($center->lon),
            rawurlencode(implode(';', $lonlats)),
            rawurlencode($profile),
        );
    }

    private static function coord(float $value): string
    {
        return sprintf('%.6F', $value);
    }
}
