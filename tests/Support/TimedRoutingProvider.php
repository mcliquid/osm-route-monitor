<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Geo\BoundingBox;
use App\Routing\DataVersion;
use App\Routing\RoutingProvider;
use App\Routing\RoutingRequest;
use App\Routing\RoutingResult;
use App\Support\FrozenClock;
use App\Support\Sleeper;

/**
 * Wraps a routing provider and advances the frozen clock like PoliteHttp would:
 * optional pause before every request after the first, plus a fixed request duration.
 */
final class TimedRoutingProvider implements RoutingProvider
{
    private bool $firstRoute = true;

    /** @var list<float> timestamps (unix) when a route() call started */
    public array $routeStartedAt = [];

    public int $inFlight = 0;
    public int $maxInFlight = 0;

    public function __construct(
        private readonly RoutingProvider $inner,
        private readonly FrozenClock $clock,
        private readonly Sleeper $sleeper,
        private readonly float $requestDurationS = 4.0,
        private readonly float $pauseS = 5.0,
    ) {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function maxPointsPerRequest(): int
    {
        return $this->inner->maxPointsPerRequest();
    }

    public function dataVersion(BoundingBox $bbox): ?DataVersion
    {
        return $this->inner->dataVersion($bbox);
    }

    public function profileHash(string $profile): ?string
    {
        return $this->inner->profileHash($profile);
    }

    public function route(RoutingRequest $request): RoutingResult
    {
        if (!$this->firstRoute && $this->pauseS > 0.0) {
            $this->sleeper->sleep($this->pauseS);
        }
        $this->firstRoute = false;
        $this->routeStartedAt[] = (float) $this->clock->now()->format('U.u');
        $this->inFlight++;
        $this->maxInFlight = max($this->maxInFlight, $this->inFlight);
        try {
            $result = $this->inner->route($request);
        } finally {
            $this->inFlight--;
        }
        if ($this->requestDurationS > 0.0) {
            $this->clock->advance('+' . (int) ceil($this->requestDurationS) . ' seconds');
        }

        return $result;
    }

    public function inner(): RoutingProvider
    {
        return $this->inner;
    }
}
