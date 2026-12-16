<?php

declare(strict_types=1);

namespace App\Finding;

/**
 * User transitions of SPECIFICATION section 7.3. System transitions live in FindingService.
 */
final class FindingStateMachine
{
    public const STATES = ['open', 'accepted', 'ignored', 'osm_error', 'resolved', 'superseded'];

    /** action => [allowed source states, target state] */
    public const USER = [
        'accept' => [['open', 'osm_error'], 'accepted'],
        'ignore' => [['open', 'osm_error'], 'ignored'],
        'mark_osm_error' => [['open', 'accepted', 'ignored'], 'osm_error'],
        'reopen' => [['accepted', 'ignored', 'osm_error', 'resolved'], 'open'],
    ];

    /** Actions that keep the state: recheck and note are allowed in every state except superseded. */
    public const STATELESS = ['recheck', 'note'];

    public static function target(string $from, string $action): string
    {
        if (in_array($action, self::STATELESS, true)) {
            if ($from === 'superseded') {
                throw new InvalidTransition('Die Meldung gehört zu einer abgelösten Referenz und kann nicht mehr bearbeitet werden.');
            }

            return $from;
        }
        $rule = self::USER[$action] ?? null;
        if ($rule === null) {
            throw new InvalidTransition('Unbekannte Aktion.');
        }
        if (!in_array($from, $rule[0], true)) {
            throw new InvalidTransition(sprintf(
                'Aktion „%s“ ist im Zustand „%s“ nicht möglich.',
                self::actionLabel($action),
                self::stateLabel($from),
            ));
        }

        return $rule[1];
    }

    /** @return list<string> actions offered in the UI for a state */
    public static function actionsFor(string $state): array
    {
        $actions = [];
        foreach (self::USER as $action => [$from]) {
            if (in_array($state, $from, true)) {
                $actions[] = $action;
            }
        }
        if ($state !== 'superseded') {
            $actions[] = 'recheck';
        }

        return $actions;
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'accept' => 'Akzeptieren',
            'ignore' => 'Ignorieren',
            'mark_osm_error' => 'Als OSM-Fehler markieren',
            'reopen' => 'Wieder öffnen',
            'recheck' => 'Erneut prüfen',
            'note' => 'Notiz speichern',
            default => $action,
        };
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'open' => 'offen',
            'accepted' => 'akzeptiert',
            'ignored' => 'ignoriert',
            'osm_error' => 'OSM-Fehler',
            'resolved' => 'behoben',
            'superseded' => 'abgelöst',
            default => $state,
        };
    }
}
