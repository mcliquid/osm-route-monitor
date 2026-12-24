<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * German display formatting for templates (stored values are UTC, ADR-17).
 */
final class Format
{
    private const STATUS = [
        'draft' => 'Entwurf',
        'setup_running' => 'Einrichtung läuft',
        'awaiting_confirmation' => 'Wartet auf Bestätigung',
        'active' => 'Aktiv',
        'paused' => 'Pausiert',
        'setup_failed' => 'Einrichtung fehlgeschlagen',
    ];

    private const RUN_STATUS = [
        'waiting' => 'Warteschlange',
        'running' => 'läuft',
        'probing' => 'Datenstand',
        'routing' => 'Routing',
        'comparing' => 'Vergleich',
        'attributing' => 'Ursachen',
        'completed' => 'Abgeschlossen',
        'skipped_unchanged' => 'Übersprungen',
        'failed' => 'Technischer Fehler',
        'cancelled' => 'Abgebrochen',
    ];

    private const RUN_TRIGGER = [
        'scheduled' => 'geplant',
        'manual' => 'manuell',
        'setup' => 'Einrichtung',
        'recheck' => 'erneut',
    ];

    private const RUN_OUTCOME = [
        'clean' => 'ohne Abweichung',
        'deviations' => 'Abweichungen',
        'routing_failure' => 'Routing fehlgeschlagen',
        'partial' => 'unvollständig (technisch)',
        'technical' => 'technischer Fehler',
    ];

    private const FINDING_STATE = [
        'open' => 'offen',
        'accepted' => 'akzeptiert',
        'ignored' => 'ignoriert',
        'osm_error' => 'OSM-Fehler',
        'resolved' => 'behoben',
        'superseded' => 'abgelöst',
    ];

    private const FINDING_KIND = [
        'detour' => 'Umleitung',
        'geometry_shift' => 'Geometrieverschiebung',
        'waypoint_shift' => 'Stützpunktverschiebung',
        'routing_failure' => 'Routing nicht möglich',
    ];

    private const LIKELY_CAUSE = [
        'unknown' => 'noch unbekannt',
        'osm_change' => 'mögliche OSM-Änderung',
        'engine_or_profile_change' => 'möglicherweise Engine/Profil',
        'no_osm_change_found' => 'keine OSM-Änderung gefunden',
    ];

    private readonly DateTimeZone $zone;

    public function __construct(string $timezone = 'Europe/Berlin')
    {
        $this->zone = new DateTimeZone($timezone);
    }

    /** "312,4 km" (one decimal below 100 km, otherwise also one decimal). */
    public function km(float $metres): string
    {
        return number_format($metres / 1000, 1, ',', '.') . ' km';
    }

    public function dateTime(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '–';
        }

        return Time::parse($iso)->setTimezone($this->zone)->format('d.m.Y H:i');
    }

    public function date(DateTimeImmutable $time): string
    {
        return $time->setTimezone($this->zone)->format('d.m.Y');
    }

    public function status(string $status): string
    {
        return self::STATUS[$status] ?? $status;
    }

    public function yesNo(bool $value): string
    {
        return $value ? 'ja' : 'nein';
    }

    public function runStatus(string $status): string
    {
        return self::RUN_STATUS[$status] ?? $status;
    }

    public function runTrigger(string $trigger): string
    {
        return self::RUN_TRIGGER[$trigger] ?? $trigger;
    }

    public function runOutcome(?string $outcome): string
    {
        return $outcome === null ? '–' : (self::RUN_OUTCOME[$outcome] ?? $outcome);
    }

    public function findingState(string $state): string
    {
        return self::FINDING_STATE[$state] ?? $state;
    }

    public function findingKind(string $kind): string
    {
        return self::FINDING_KIND[$kind] ?? $kind;
    }

    public function findingSeverity(string $severity): string
    {
        return $severity === 'major' ? 'wesentlich' : 'gering';
    }

    public function likelyCause(string $cause): string
    {
        return self::LIKELY_CAUSE[$cause] ?? $cause;
    }
}
