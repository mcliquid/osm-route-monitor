<?php

declare(strict_types=1);

namespace App\Attribution;

/** Tag diff between old and new OSM tag maps. */
final class CauseTagDiff
{
    /**
     * @param array<string,string> $old
     * @param array<string,string> $new
     * @return array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>}
     */
    public static function diff(array $old, array $new): array
    {
        $added = [];
        $removed = [];
        $changed = [];
        foreach ($new as $key => $value) {
            if (!array_key_exists($key, $old)) {
                $added[$key] = $value;
            } elseif ($old[$key] !== $value) {
                $changed[$key] = [$old[$key], $value];
            }
        }
        foreach ($old as $key => $value) {
            if (!array_key_exists($key, $new)) {
                $removed[$key] = $value;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     */
    public static function isEmpty(array $diff): bool
    {
        return $diff['added'] === [] && $diff['removed'] === [] && $diff['changed'] === [];
    }
}