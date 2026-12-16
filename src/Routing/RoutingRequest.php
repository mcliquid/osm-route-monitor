<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\LatLon;

final class RoutingRequest
{
    /**
     * @param list<LatLon> $points
     * @param array<string,string> $profileParams profile parameter overrides
     */
    public function __construct(
        public readonly array $points,
        public readonly string $profile,
        public readonly array $profileParams = [],
    ) {
    }
}
