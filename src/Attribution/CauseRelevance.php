<?php

declare(strict_types=1);

namespace App\Attribution;

/** Simple relevance tiers for cause display (no numeric score). */
final class CauseRelevance
{
    public const LIKELY = 'likely';
    public const POSSIBLE = 'possible';
    public const UNLIKELY = 'unlikely';

    private const LIKELY_KEYS = [
        'highway', 'access', 'bicycle', 'vehicle', 'motorroad', 'bicycle_road', 'motor_vehicle',
        'oneway', 'junction', 'construction', 'barrier',
    ];

    private const POSSIBLE_KEYS = [
        'surface', 'smoothness', 'tracktype', 'foot', 'route',
    ];

  /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     */
    public static function tier(OsmChange $change, array $diff, bool $geometryChanged, bool $membersChanged = false): string
    {
        if ($change->action === 'delete' && $change->visible && isset($change->oldTags['highway'])) {
            return self::UNLIKELY;
        }
        if ($change->action === 'create' && isset($change->newTags['highway'])) {
            return self::LIKELY;
        }
        if ($change->action === 'delete' && !$change->visible) {
            return self::LIKELY;
        }
        $isRestriction = $change->type === 'relation'
            && (($change->newTags['type'] ?? $change->oldTags['type'] ?? '') === 'restriction');
        if ($membersChanged && $isRestriction) {
            return self::LIKELY;
        }
        if (isset($change->newTags['barrier']) || isset($change->oldTags['barrier']) || $isRestriction) {
            return self::LIKELY;
        }

        $keys = array_unique([
            ...array_keys($diff['added']),
            ...array_keys($diff['removed']),
            ...array_keys($diff['changed']),
        ]);
        foreach ($keys as $key) {
            if (self::matchesLikely($key)) {
                return self::LIKELY;
            }
        }
        foreach ($keys as $key) {
            if (self::matchesPossible($key)) {
                return self::POSSIBLE;
            }
        }
        if ($geometryChanged && ($change->type === 'way' || $change->type === 'node')) {
            return self::POSSIBLE;
        }

        return self::UNLIKELY;
    }

    private static function matchesLikely(string $key): bool
    {
        if (in_array($key, self::LIKELY_KEYS, true)) {
            return true;
        }
        if (str_starts_with($key, 'oneway:') || str_starts_with($key, 'bicycle:') || str_starts_with($key, 'access:')) {
            return true;
        }

        return false;
    }

    private static function matchesPossible(string $key): bool
    {
        if (in_array($key, self::POSSIBLE_KEYS, true)) {
            return true;
        }

        return str_starts_with($key, 'cycleway');
    }
}