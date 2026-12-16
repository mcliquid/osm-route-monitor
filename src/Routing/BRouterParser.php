<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\LatLon;

/**
 * Parses the BRouter GeoJSON response (format=geojson) into a RoutingResult.
 *
 * Observed with BRouter 1.7.x (fixture tests/fixtures/brouter/palma_2pts.geojson): properties.track-length is a
 * string in metres, "creator" holds the engine version, the "messages" table has a header row followed by one
 * row per way section, and the "Distance" column is the length of that section (the sum equals track-length).
 * The parser still detects a cumulative "Distance" column defensively (SPECIFICATION section 5.4).
 */
final class BRouterParser
{
    /**
     * @throws RoutingException INVALID_RESPONSE for structurally broken responses
     */
    public static function parse(string $body, int $durationMs, int $responseBytes): RoutingResult
    {
        $data = json_decode($body, true, 64);
        if (!is_array($data)) {
            throw self::invalid('The response is not valid JSON.');
        }
        $features = $data['features'] ?? null;
        $feature = is_array($features) ? ($features[0] ?? null) : null;
        if (!is_array($feature)) {
            throw self::invalid('The response contains no feature.');
        }

        $geometry = self::geometry($feature);
        $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];

        $trackLength = $properties['track-length'] ?? null;
        if (!is_numeric($trackLength) || (float) $trackLength <= 0.0) {
            throw self::invalid('The response has no positive track-length.');
        }
        $lengthM = (float) $trackLength;

        $creator = $properties['creator'] ?? null;
        $engine = is_string($creator) && trim($creator) !== '' ? trim($creator) : 'unknown';

        $messages = $properties['messages'] ?? null;
        $segments = is_array($messages) ? self::waySegments($messages, $lengthM) : [];

        return new RoutingResult($geometry, $lengthM, $segments, $engine, $durationMs, $responseBytes);
    }

    /**
     * Way segments from the "messages" table. Columns are resolved by header name, never by index.
     *
     * @param array<array-key,mixed> $messages
     * @return list<WaySegment> adjacent sections with identical tags are merged
     */
    public static function waySegments(array $messages, float $trackLength): array
    {
        $header = $messages[0] ?? null;
        if (!is_array($header)) {
            return [];
        }
        $distanceColumn = array_search('Distance', $header, true);
        $tagsColumn = array_search('WayTags', $header, true);
        if ($distanceColumn === false || $tagsColumn === false) {
            return [];
        }

        $rows = [];
        foreach (array_slice($messages, 1) as $row) {
            if (!is_array($row) || !array_key_exists($distanceColumn, $row)) {
                continue;
            }
            $distance = is_numeric($row[$distanceColumn]) ? max(0.0, (float) $row[$distanceColumn]) : 0.0;
            $tags = isset($row[$tagsColumn]) && is_string($row[$tagsColumn]) ? $row[$tagsColumn] : '';
            $rows[] = [$distance, $tags];
        }
        if ($rows === []) {
            return [];
        }

        $cumulative = self::looksCumulative(array_column($rows, 0), $trackLength);

        $segments = [];
        $position = 0.0;
        $previous = 0.0;
        foreach ($rows as [$distance, $tags]) {
            if ($cumulative) {
                $from = $previous;
                $to = max($previous, $distance);
                $previous = $to;
            } else {
                $from = $position;
                $to = $position + $distance;
                $position = $to;
            }
            if ($to <= $from) {
                continue;
            }
            $last = $segments === [] ? null : $segments[array_key_last($segments)];
            if ($last !== null && $last->waytags === $tags) {
                $segments[array_key_last($segments)] = new WaySegment($last->fromM, $to, $tags);
            } else {
                $segments[] = new WaySegment($from, $to, $tags);
            }
        }

        return $segments;
    }

    /**
     * @param list<float> $distances
     */
    private static function looksCumulative(array $distances, float $trackLength): bool
    {
        if (count($distances) < 2) {
            return false;
        }
        $tolerance = max(5.0, 0.02 * $trackLength);
        $sum = array_sum($distances);
        $last = $distances[array_key_last($distances)];
        $monotonic = true;
        for ($i = 1, $n = count($distances); $i < $n; $i++) {
            if ($distances[$i] < $distances[$i - 1]) {
                $monotonic = false;
                break;
            }
        }

        return $monotonic && abs($sum - $trackLength) > $tolerance && abs($last - $trackLength) <= $tolerance;
    }

    /**
     * @param array<array-key,mixed> $feature
     * @return list<LatLon>
     */
    private static function geometry(array $feature): array
    {
        $geometry = $feature['geometry'] ?? null;
        $coordinates = is_array($geometry) ? ($geometry['coordinates'] ?? null) : null;
        if (!is_array($coordinates) || count($coordinates) < 2) {
            throw self::invalid('The response has fewer than two coordinates.');
        }

        $points = [];
        foreach ($coordinates as $coordinate) {
            if (
                !is_array($coordinate) || !isset($coordinate[0], $coordinate[1])
                || !is_numeric($coordinate[0]) || !is_numeric($coordinate[1])
            ) {
                throw self::invalid('The response contains a malformed coordinate.');
            }
            $lon = (float) $coordinate[0];
            $lat = (float) $coordinate[1];
            if (!is_finite($lon) || !is_finite($lat) || abs($lat) > 90.0 || abs($lon) > 180.0) {
                throw self::invalid('The response contains a coordinate out of range.');
            }
            $points[] = new LatLon($lat, $lon);
        }

        return $points;
    }

    private static function invalid(string $message): RoutingException
    {
        return new RoutingException($message, ErrorClass::INVALID_RESPONSE);
    }
}
