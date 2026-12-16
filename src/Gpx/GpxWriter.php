<?php

declare(strict_types=1);

namespace App\Gpx;

use App\Geo\LatLon;
use XMLWriter;

/**
 * Generates GPX 1.1 with a single track and segment (SPECIFICATION section 4.2, downloads).
 */
final class GpxWriter
{
    public const NAMESPACE_URI = 'http://www.topografix.com/GPX/1/1';

    /** @param list<LatLon> $points */
    public static function write(array $points, string $name): string
    {
        $name = self::xmlText($name);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('gpx');
        $xml->writeAttribute('version', '1.1');
        $xml->writeAttribute('creator', 'OSM Route Monitor');
        $xml->writeAttribute('xmlns', self::NAMESPACE_URI);
        $xml->startElement('metadata');
        $xml->writeElement('name', $name);
        $xml->endElement();
        $xml->startElement('trk');
        $xml->writeElement('name', $name);
        $xml->startElement('trkseg');
        foreach ($points as $point) {
            $xml->startElement('trkpt');
            $xml->writeAttribute('lat', sprintf('%.6F', $point->lat));
            $xml->writeAttribute('lon', sprintf('%.6F', $point->lon));
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    /** Remove characters that are not allowed in XML 1.0 and invalid UTF-8. */
    private static function xmlText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
    }
}
