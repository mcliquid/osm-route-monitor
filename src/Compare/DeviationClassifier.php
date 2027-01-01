<?php

declare(strict_types=1);

namespace App\Compare;

/**
 * Kind, severity and German title of a deviation (SPECIFICATION section 6.6).
 */
final class DeviationClassifier
{
    public const ROUGH_HIGHWAY = ['track', 'path', 'footway', 'bridleway', 'steps'];
    public const ROUGH_SURFACE = ['unpaved', 'gravel', 'dirt', 'ground', 'grass', 'sand', 'compacted', 'fine_gravel'];

    public static function classify(Deviation $d, CompareConfig $c): Deviation
    {
        $kind = $d->kind;
        if ($kind === 'detour' || $kind === 'geometry_shift') {
            $kind = self::isGeometryShift($d, $c) ? 'geometry_shift' : 'detour';
        }

        return $d->classified($kind, self::severity($kind, $d, $c), self::title($kind, $d));
    }

    private static function isGeometryShift(Deviation $d, CompareConfig $c): bool
    {
        return $d->maxDistanceM <= $c->shiftMaxDistanceM
            && abs($d->deltaLengthM()) <= max(30.0, $c->shiftMaxDeltaRatio * $d->refLengthM())
            && self::leading($d->refTagValues, 'highway') === self::leading($d->curTagValues, 'highway');
    }

    private static function severity(string $kind, Deviation $d, CompareConfig $c): string
    {
        if ($kind === 'routing_failure' || $kind === 'waypoint_shift') {
            return 'major';
        }
        if (abs($d->deltaLengthM()) >= $c->majorDeltaM || $d->refLengthM() >= $c->majorRefLengthM) {
            return 'major';
        }
        foreach (['highway' => self::ROUGH_HIGHWAY, 'surface' => self::ROUGH_SURFACE] as $key => $rough) {
            $before = $d->refTagValues[$key] ?? [];
            foreach ($d->curTagValues[$key] ?? [] as $value) {
                if (in_array($value, $rough, true) && !in_array($value, $before, true)) {
                    return 'major';
                }
            }
        }

        return 'minor';
    }

    private static function title(string $kind, Deviation $d): string
    {
        $range = self::kmRange($d->refFromM, $d->refToM);

        return match ($kind) {
            'routing_failure' => 'Routing nicht möglich ' . $range,
            'waypoint_shift' => $d->waypointUnmatched
                ? sprintf('Stützpunkt %d nicht mehr auf der Route bei km %s', ($d->waypointIndex ?? 0) + 1, self::km(($d->refFromM + $d->refToM) / 2))
                : sprintf('Stützpunkt %d verschoben bei km %s (%s)', ($d->waypointIndex ?? 0) + 1, self::km(($d->refFromM + $d->refToM) / 2), self::metres($d->maxDistanceM)),
            'geometry_shift' => sprintf('Geometrieverschiebung %s (max. %s)', $range, self::metres($d->maxDistanceM)),
            default => sprintf('Umleitung %s (%s)', $range, self::signedLength($d->deltaLengthM())) . self::tagChange($d),
        };
    }

    /** Length-weighted dominant tag on each line (two different ways, not an OSM tag change). */
    private static function tagChange(Deviation $d): string
    {
        foreach (['highway', 'surface'] as $key) {
            $before = self::leading($d->refTagValues, $key);
            $after = self::leading($d->curTagValues, $key);
            if ($after !== null && $before !== $after) {
                return $before === null
                    ? sprintf(', größter Anteil jetzt %s', $after)
                    : sprintf(', größter Anteil bisher %s, jetzt %s', $before, $after);
            }
        }

        return '';
    }

    /** @param array<string,list<string>> $tagValues */
    private static function leading(array $tagValues, string $key): ?string
    {
        $values = $tagValues[$key] ?? [];

        return $values === [] ? null : $values[0];
    }

    public static function kmRange(float $from, float $to): string
    {
        $a = self::km($from);
        $b = self::km($to);

        return $a === $b ? 'km ' . $a : 'km ' . $a . '–' . $b;
    }

    public static function km(float $metres): string
    {
        return number_format($metres / 1000, 1, ',', '.');
    }

    private static function metres(float $metres): string
    {
        return number_format($metres, 0, ',', '.') . ' m';
    }

    public static function signedLength(float $metres): string
    {
        $sign = $metres < 0 ? '−' : '+';
        $abs = abs($metres);

        return $abs >= 1000
            ? $sign . number_format($abs / 1000, 1, ',', '.') . ' km'
            : $sign . number_format($abs, 0, ',', '.') . ' m';
    }
}
