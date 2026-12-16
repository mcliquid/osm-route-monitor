<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\BoundingBox;

interface RoutingProvider
{
    /** Unique name for limits and logs, e.g. "brouter". */
    public function name(): string;

    /**
     * Routes through all points in order.
     *
     * @throws RoutingException classified according to SPECIFICATION section 10; this includes the classes
     *         LIMIT_REACHED and CIRCUIT_OPEN (with retryAfterSeconds), which wrap the corresponding Net exceptions
     * @throws \App\Net\BudgetExceeded the pause before the request does not fit into the slice; the slice ends
     */
    public function route(RoutingRequest $request): RoutingResult;

    /** Data-state fingerprint for an area without routing, or null if unknown (then nothing is ever skipped). */
    public function dataVersion(BoundingBox $bbox): ?DataVersion;

    /** sha256 of the profile or null if unknown. May be cached. */
    public function profileHash(string $profile): ?string;

    /** Maximum number of points per request. */
    public function maxPointsPerRequest(): int;
}
