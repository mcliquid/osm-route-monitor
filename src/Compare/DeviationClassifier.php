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
            && self::dominant($d->refWaytags, 'highway') === self::dominant($d->curWaytags, 'highway');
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

    /** ", statt highway=secondary jetzt highway=track" if the dominant highway (or else surface) changed. */
    private static function tagChange(Deviation $d): string
    {
        foreach (['highway', 'surface'] as $key) {
            $before = self::dominant($d->refWaytags, $key);
            $after = self::dominant($d->curWaytags, $key);
            if ($after !== null && $before !== $after) {
                return $before === null
                    ? sprintf(', jetzt %s=%s', $key, $after)
                    : sprintf(', statt %s=%s jetzt %s=%s', $key, $before, $key, $after);
            }
        }

        return '';
    }

    /** @param list<string> $waytags dominant way tags, most important first */
    private static function dominant(array $waytags, string $key): ?string
    {
        foreach ($waytags as $tags) {
            $value = WayTags::value($tags, $key);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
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
