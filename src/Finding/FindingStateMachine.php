<?php

declare(strict_types=1);

namespace App\Finding;

/**
 * User transitions (Block B: open, ignored, resolved).
 */
final class FindingStateMachine
{
    public const STATES = ['open', 'ignored', 'resolved'];

    /** action => [allowed source states, target state] */
    public const USER = [
        'ignore' => [['open'], 'ignored'],
        'reopen' => [['ignored', 'resolved'], 'open'],
    ];

    public const STATELESS = ['recheck', 'note'];

    public static function target(string $from, string $action): string
    {
        if (in_array($action, self::STATELESS, true)) {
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

    /** @return list<string> */
    public static function actionsFor(string $state): array
    {
        $actions = [];
        foreach (self::USER as $action => [$from]) {
            if (in_array($state, $from, true)) {
                $actions[] = $action;
            }
        }
        if (in_array($state, ['open', 'ignored', 'resolved'], true)) {
            $actions[] = 'recheck';
        }

        return $actions;
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'ignore' => 'Ignorieren',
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
            'ignored' => 'ignoriert',
            'resolved' => 'behoben',
            default => $state,
        };
    }
}