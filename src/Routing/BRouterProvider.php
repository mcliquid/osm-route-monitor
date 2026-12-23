<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\BoundingBox;
use App\Geo\Haversine;
use App\Net\CircuitOpen;
use App\Net\HttpResponse;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Net\RetryAfter;
use App\Support\Clock;
use InvalidArgumentException;

/**
 * Routing through a BRouter server (default: brouter.de). All requests go through PoliteHttp.
 *
 * LimitReached and CircuitOpen are translated into RoutingException (classes LIMIT_REACHED / CIRCUIT_OPEN, with
 * retryAfterSeconds), so callers only have to handle one exception type plus BudgetExceeded (the slice ends).
 */
final class BRouterProvider implements RoutingProvider
{
    /** Body fragments (lower case) of a 400 answer that mean "the OSM data does not allow a route" (ROUTING_FAILURE). */
    public const ROUTING_FAILURE_MARKERS = ['not mapped', 'island', 'no track', 'no route'];

    /** Body fragments (lower case) that mean the engine gave up because of its own time limit (ENGINE_TIMEOUT). */
    public const ENGINE_TIMEOUT_MARKERS = ['operation killed', 'timeout'];

    public function __construct(
        private readonly PoliteHttp $http,
        private readonly DataVersionProbe $probe,
        private readonly Clock $clock,
        private readonly NetPolicy $policy,
        private readonly string $baseUrl,
        private readonly int $timeoutS,
        private readonly int $maxPoints,
    ) {
    }

    public function name(): string
    {
        return NetPolicy::BROUTER;
    }

    public function maxPointsPerRequest(): int
    {
        return $this->maxPoints;
    }

    /**
     * The request URL. Coordinates are formatted with six decimals and a decimal point regardless of the locale;
     * the "|" separator is URL-encoded.
     */
    public function buildUrl(RoutingRequest $request): string
    {
        $count = count($request->points);
        if ($count < 2 || $count > $this->maxPoints) {
            throw new InvalidArgumentException('A BRouter request needs between 2 and ' . $this->maxPoints . ' points, got ' . $count . '.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $request->profile) !== 1) {
            throw new InvalidArgumentException('Invalid routing profile name.');
        }

        $points = [];
        foreach ($request->points as $point) {
            $points[] = sprintf('%.6F,%.6F', $point->lon, $point->lat);
        }
        $url = rtrim($this->baseUrl, '/') . '/brouter?lonlats=' . implode('%7C', $points)
            . '&profile=' . rawurlencode($request->profile)
            . '&alternativeidx=0&format=geojson&timode=0';
        foreach ($request->profileParams as $key => $value) {
            $url .= '&profile:' . rawurlencode((string) $key) . '=' . rawurlencode($value);
        }

        return $url;
    }

    public function route(RoutingRequest $request): RoutingResult
    {
        $url = $this->buildUrl($request);
        $startedAt = (float) $this->clock->now()->format('U.u');

        try {
            $response = $this->http->request(NetPolicy::BROUTER, 'brouter', 'GET', $url, [], null, $this->timeoutS);
        } catch (NetworkException $e) {
            throw new RoutingException($e->getMessage(), ErrorClass::NETWORK);
        } catch (LimitReached $e) {
            throw new RoutingException($e->getMessage(), ErrorClass::LIMIT_REACHED, null, $this->secondsUntil($e->retryAt));
        } catch (CircuitOpen $e) {
            throw new RoutingException($e->getMessage(), ErrorClass::CIRCUIT_OPEN, null, $this->secondsUntil($e->until));
        }
        $durationMs = max(0, (int) round(((float) $this->clock->now()->format('U.u') - $startedAt) * 1000));

        if ($response->status === 200) {
            try {
                $result = BRouterParser::parse($response->body, $durationMs, $response->bytes());
                self::validatePlausibility($result, $request);
                $this->http->confirmSuccess(NetPolicy::BROUTER);

                return $result;
            } catch (RoutingException $e) {
                if ($e->class === ErrorClass::INVALID_RESPONSE) {
                    $this->http->recordSemanticFailure(NetPolicy::BROUTER, 'invalid geojson');
                }
                throw $e;
            }
        }

        throw $this->classify($response);
    }

    public function dataVersion(BoundingBox $bbox): ?DataVersion
    {
        return $this->probe->dataVersion($bbox);
    }

    public function profileHash(string $profile): ?string
    {
        return $this->probe->profileHash($profile);
    }

    /** Maps a non-200 answer to an error class (SPECIFICATION section 10.1). */
    public function classify(HttpResponse $response): RoutingException
    {
        $status = $response->status;
        $body = strtolower(substr($response->body, 0, 2000));
        $excerpt = trim(substr($response->body, 0, 200));
        $message = 'BRouter answered HTTP ' . $status . ($excerpt === '' ? '' : ': ' . $excerpt);

        if ($status === 403) {
            return new RoutingException($message, ErrorClass::HTTP_403, $status);
        }
        if ($status === 429) {
            $retryAfter = RetryAfter::seconds($response->header('retry-after'), $this->clock->now(), $this->policy->retryAfterCapS);

            return new RoutingException($message, ErrorClass::HTTP_429, $status, $retryAfter);
        }
        if ($status === 400 || ($status >= 500 && $status <= 599)) {
            if (self::containsAny($body, self::ENGINE_TIMEOUT_MARKERS)) {
                return new RoutingException($message, ErrorClass::ENGINE_TIMEOUT, $status);
            }
            if ($status === 400 && self::containsAny($body, self::ROUTING_FAILURE_MARKERS)) {
                return new RoutingException($message, ErrorClass::ROUTING_FAILURE, $status);
            }
            if ($status >= 500) {
                return new RoutingException($message, ErrorClass::HTTP_5XX, $status);
            }

            return new RoutingException($message, ErrorClass::HTTP_4XX_OTHER, $status);
        }
        if ($status >= 400 && $status <= 499) {
            return new RoutingException($message, ErrorClass::HTTP_4XX_OTHER, $status);
        }

        return new RoutingException($message, ErrorClass::INVALID_RESPONSE, $status);
    }

    private static function validatePlausibility(RoutingResult $result, RoutingRequest $request): void
    {
        if (count($result->geometry) < 2 || count($request->points) < 2) {
            throw new RoutingException('The response geometry is too short.', ErrorClass::INVALID_RESPONSE);
        }
        $start = $request->points[0];
        $end = $request->points[array_key_last($request->points)];
        $geomStart = $result->geometry[0];
        $geomEnd = $result->geometry[array_key_last($result->geometry)];
        $max = 75_000.0;
        if (Haversine::distance($geomStart, $start) > $max || Haversine::distance($geomEnd, $end) > $max) {
            throw new RoutingException('The response geometry is not near the requested waypoints.', ErrorClass::INVALID_RESPONSE);
        }
    }

    /** @param list<string> $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function secondsUntil(\DateTimeImmutable $time): int
    {
        return max(0, $time->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
