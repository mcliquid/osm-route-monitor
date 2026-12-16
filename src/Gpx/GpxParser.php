<?php

declare(strict_types=1);

namespace App\Gpx;

use App\Geo\LatLon;
use App\Support\ValidationException;
use XMLReader;

/**
 * Streaming GPX reader (SPECIFICATION section 4.1 steps 2-4, ARCHITECTURE section 9).
 *
 * Security: a DOCTYPE anywhere in the content is refused before libxml sees it (also in UTF-16 input,
 * where the ASCII marker is interleaved with NUL bytes), the reader runs with LIBXML_NONET and without
 * LIBXML_NOENT / LIBXML_DTDLOAD, and a DOC_TYPE node is rejected again as a second line of defence.
 */
final class GpxParser
{
    public const MSG_DOCTYPE = 'GPX mit DOCTYPE wird aus Sicherheitsgründen nicht akzeptiert.';

    private const NUMBER = '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/';

    /**
     * @throws ValidationException with a German message
     */
    public function parse(string $content, int $maxPoints = 200000): ParsedGpx
    {
        if (stripos(str_replace("\0", '', $content), '<!DOCTYPE') !== false) {
            throw new ValidationException(self::MSG_DOCTYPE);
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = XMLReader::XML($content, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);
        if (!$reader instanceof XMLReader) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            throw new ValidationException('Die Datei ist kein gültiges XML.');
        }

        try {
            return $this->read($reader, $maxPoints);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function read(XMLReader $reader, int $maxPoints): ParsedGpx
    {
        /** @var list<list<LatLon>> $trackSegments */
        $trackSegments = [];
        /** @var list<list<LatLon>> $routes */
        $routes = [];
        /** @var array<int,string> $stack element names by depth */
        $stack = [];
        $total = 0;
        $trackPointNo = 0;
        $routePointNo = 0;
        $sawRoot = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new ValidationException(self::MSG_DOCTYPE);
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            $name = $reader->localName;
            $depth = $reader->depth;
            if ($depth === 0) {
                if ($name !== 'gpx') {
                    throw new ValidationException('Die Datei ist keine GPX-Datei (Wurzelelement <gpx> fehlt).');
                }
                $sawRoot = true;
            }
            $stack[$depth] = $name;
            $parent = $stack[$depth - 1] ?? '';
            $grandParent = $stack[$depth - 2] ?? '';

            if ($name === 'trkseg' && $depth === 2 && $parent === 'trk') {
                $trackSegments[] = [];
            } elseif ($name === 'rte' && $depth === 1) {
                $routes[] = [];
            } elseif ($name === 'trkpt' && $depth === 3 && $parent === 'trkseg' && $grandParent === 'trk' && $trackSegments !== []) {
                $trackPointNo++;
                $trackSegments[count($trackSegments) - 1][] = $this->point($reader, $trackPointNo);
                $this->assertWithinLimit(++$total, $maxPoints);
            } elseif ($name === 'rtept' && $depth === 2 && $parent === 'rte' && $routes !== []) {
                $routePointNo++;
                $routes[count($routes) - 1][] = $this->point($reader, $routePointNo);
                $this->assertWithinLimit(++$total, $maxPoints);
            }
        }

        if (self::hasXmlErrors()) {
            throw new ValidationException('Die Datei ist kein gültiges XML.');
        }
        if (!$sawRoot) {
            throw new ValidationException('Die Datei ist keine GPX-Datei (Wurzelelement <gpx> fehlt).');
        }

        $segments = [];
        $trackPointCount = 0;
        foreach ($trackSegments as $segment) {
            $trackPointCount += count($segment);
        }
        foreach ($trackPointCount > 0 ? $trackSegments : $routes as $segment) {
            if ($segment !== []) {
                $segments[] = $segment;
            }
        }

        return new ParsedGpx($segments);
    }

    private function assertWithinLimit(int $total, int $maxPoints): void
    {
        if ($total > $maxPoints) {
            throw new ValidationException('Die Datei enthält zu viele Punkte (maximal ' . $maxPoints . ').');
        }
    }

    private function point(XMLReader $reader, int $number): LatLon
    {
        $lat = self::number($reader->getAttribute('lat'));
        $lon = self::number($reader->getAttribute('lon'));
        if ($lat === null || $lon === null || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
            throw new ValidationException('Ungültige Koordinaten bei Punkt ' . $number . '.');
        }

        return new LatLon($lat, $lon);
    }

    private static function number(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if (preg_match(self::NUMBER, $value) !== 1) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }

    private static function hasXmlErrors(): bool
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                return true;
            }
        }

        return false;
    }
}
