<?php

declare(strict_types=1);

namespace App\Planning;

use InvalidArgumentException;

/**
 * An ordered waypoint set (table waypoint_sets.waypoints). At least start and end.
 */
final class WaypointPlan
{
    /** @param list<Waypoint> $waypoints */
    public function __construct(public readonly array $waypoints)
    {
        if (count($waypoints) < 2) {
            throw new InvalidArgumentException('A waypoint plan needs at least a start and an end point.');
        }
    }

    public function count(): int
    {
        return count($this->waypoints);
    }

    public function toJson(): string
    {
        return json_encode(array_map(static fn (Waypoint $w): array => $w->toArray(), $this->waypoints), JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): self
    {
        $rows = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($rows)) {
            throw new InvalidArgumentException('Invalid waypoint JSON.');
        }
        $waypoints = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Invalid waypoint JSON.');
            }
            $waypoints[] = Waypoint::fromArray($row);
        }

        return new self($waypoints);
    }
}
