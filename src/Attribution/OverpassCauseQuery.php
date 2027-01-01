<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Resampler;
use App\Geo\Track;

/** Builds a single spatially scoped Overpass adiff query for a finding. */
final class OverpassCauseQuery
{
    public const MAX_LINE_M = 25_000.0;
    private const RADIUS_M = 25;
    private const SAMPLE_STEP_M = 80.0;

    /**
     * @return array{query:string,length_m:float,points:int}|array{error:string}
     */
    public static function build(string $refEncoded, string $curEncoded, string $fromIso, string $toIso): array
    {
        $ref = Polyline::decode($refEncoded);
        $cur = Polyline::decode($curEncoded);
        if ($ref === [] && $cur === []) {
            return ['error' => 'Keine Geometrie für die Untersuchung vorhanden.'];
        }
        $refLen = $ref === [] ? 0.0 : (new Track($ref))->length();
        $curLen = $cur === [] ? 0.0 : (new Track($cur))->length();
        $length = max($refLen, $curLen);
        if ($length > self::MAX_LINE_M) {
            return ['error' => sprintf(
                'Der Streckenabschnitt ist länger als %s km; eine Overpass-Anfrage wurde nicht gesendet.',
                number_format(self::MAX_LINE_M / 1000, 0, ',', '.'),
            )];
        }

        $literals = [];
        if ($ref !== []) {
            $literals[] = self::lineLiteral(Resampler::resample($ref, self::SAMPLE_STEP_M));
        }
        if ($cur !== []) {
            $literals[] = self::lineLiteral(Resampler::resample($cur, self::SAMPLE_STEP_M));
        }
        if ($literals === []) {
            return ['error' => 'Keine Geometrie für die Untersuchung vorhanden.'];
        }

        $from = self::overpassTime($fromIso);
        $to = self::overpassTime($toIso);
        $wayFilters = '';
        $barrierFilters = '';
        foreach ($literals as $literal) {
            $wayFilters .= 'way["highway"](around:' . self::RADIUS_M . ',' . $literal . ');';
            $barrierFilters .= 'node(around:' . self::RADIUS_M . ',' . $literal . ')[~"^(barrier|highway|access|bicycle)$"~"."];';
        }

        $query = sprintf(
            '[out:xml][timeout:20][maxsize:67108864][adiff:"%s","%s"];(%s)->.w;node(w.w)->.n;(%s)->.b;rel(bn.n)["type"="restriction"]->.r;(.w;.n;.b;.r;);out meta geom;',
            $from,
            $to,
            $wayFilters,
            $barrierFilters,
        );

        $points = 0;
        foreach ($literals as $literal) {
            $points += substr_count($literal, ',') + 1;
        }

        return ['query' => $query, 'length_m' => $length, 'points' => $points];
    }

    /** @param list<LatLon> $points */
    private static function lineLiteral(array $points): string
    {
        $parts = [];
        foreach ($points as $point) {
            $parts[] = sprintf('%.6F,%.6F', $point->lat, $point->lon);
        }

        return implode(',', $parts);
    }

    private static function overpassTime(string $iso): string
    {
        return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}