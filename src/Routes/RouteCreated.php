<?php

declare(strict_types=1);

namespace App\Routes;

final class RouteCreated
{
    /** @param list<string> $warnings German upload warnings (e.g. gaps between segments) */
    public function __construct(public readonly int $id, public readonly array $warnings)
    {
    }
}
