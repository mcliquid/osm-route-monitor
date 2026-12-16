<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\BoundingBox;
use App\Geo\GeoMath;
use App\Geo\Haversine;
use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\Track;
use App\Geo\Xy;
use App\Support\Time;
use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministic routing double for tests and local development (routing.provider = 'fake', only with app.env = 'dev').
 *
 * It "routes" along a base polyline (the world as it is today) and applies a scenario of changes on top, so that
 * tests can simulate OSM edits without any network access:
 *
 * - detour:  between base positions from_m..to_m the result follows another polyline instead of the base.
 *            Via points are honoured like in a real router: a request that has a point (including its first and
 *            last point) strictly inside the detour range is forced onto the base there, so the detour is not applied.
 *            A detour is also only applied when the request spans it completely.
 * - shift:   base points between from_m..to_m are moved by (dx_m east, dy_m north).
 * - failure: a request that overlaps from_m..to_m fails with the given ErrorClass (times = null: always).
 *
 * Every request point is snapped to the base: the first point to the globally nearest base position, each following
 * point to the nearest position that is not before the previous one (so out-and-back routes work).
 *
 * Scenario file (JSON, convention data/fake_scenario.json): see fromScenario().
 */
final class FakeRoutingProvider implements RoutingProvider
{
    private const DEFAULT_WAYTAGS = 'highway=secondary surface=asphalt';

    /** @var list<array{from:float,to:float,points:list<LatLon>,waytags:string,forced:bool}> */
    private array $detours = [];

    /** @var list<array{from:float,to:float,dx:float,dy:float}> */
    private array $shifts = [];

    /** @var list<array{from:float,to:float,class:ErrorClass,message:string,remaining:?int}> */
    private array $failures = [];

    /** @var list<RoutingRequest> */
    private array $requests = [];

    private ?DataVersion $dataVersion = null;
    private ?string $profileHash = null;
    private readonly Projection $projection;

    /** @var list<Xy> */
    private readonly array $baseXy;

    public function __construct(
        private readonly Track $base,
        private readonly string $engineVersion = 'FakeRouter-1.0',
        private readonly int $maxPoints = 15,
        private readonly string $baseWaytags = self::DEFAULT_WAYTAGS,
    ) {
        if ($base->count() < 2) {
            throw new InvalidArgumentException('The fake base track needs at least two points.');
        }
        $this->projection = Projection::forPoints($base->points);
        $this->baseXy = $this->projection->toXyAll($base->points);
    }

    /**
     * Scenario format:
     * {
     *   "base": "<encoded polyline, precision 6>", "engine_version": "...", "max_points": 15, "base_waytags": "...",
     *   "data_version": {"fingerprint": "...", "snapshot_time": "2027-01-01T00:00:00Z"} | null,
     *   "profile_hash": "..." | null,
     *   "detours":  [{"from_m": 0, "to_m": 0, "polyline": "...", "waytags": "...", "forced_by_via": true}],
     *   "shifts":   [{"from_m": 0, "to_m": 0, "dx_m": 0, "dy_m": 0}],
     *   "failures": [{"from_m": 0, "to_m": 0, "class": "ROUTING_FAILURE", "message": "...", "times": null}]
     * }
     *
     * @param array<string,mixed> $scenario
     */
    public static function fromScenario(array $scenario): self
    {
        $encoded = $scenario['base'] ?? null;
        if (!is_string($encoded)) {
            throw new InvalidArgumentException('Scenario needs a "base" polyline.');
        }
        $provider = new self(
            new Track(Polyline::decode($encoded)),
            is_string($scenario['engine_version'] ?? null) ? $scenario['engine_version'] : 'FakeRouter-1.0',
            is_int($scenario['max_points'] ?? null) ? $scenario['max_points'] : 15,
            is_string($scenario['base_waytags'] ?? null) ? $scenario['base_waytags'] : self::DEFAULT_WAYTAGS,
        );

        foreach (self::rows($scenario, 'detours') as $row) {
            $provider->addDetour(
                self::num($row, 'from_m'),
                self::num($row, 'to_m'),
                Polyline::decode((string) ($row['polyline'] ?? '')),
                is_string($row['waytags'] ?? null) ? $row['waytags'] : 'highway=track',
                ($row['forced_by_via'] ?? true) !== false,
            );
        }
        foreach (self::rows($scenario, 'shifts') as $row) {
            $provider->addShift(self::num($row, 'from_m'), self::num($row, 'to_m'), self::num($row, 'dx_m'), self::num($row, 'dy_m'));
        }
        foreach (self::rows($scenario, 'failures') as $row) {
            $class = ErrorClass::tryFrom((string) ($row['class'] ?? ''));
            if ($class === null) {
                throw new InvalidArgumentException('Unknown error class in scenario.');
            }
            $times = $row['times'] ?? null;
            $provider->addFailure(
                self::num($row, 'from_m'),
                self::num($row, 'to_m'),
                $class,
                is_string($row['message'] ?? null) ? $row['message'] : 'fake failure',
                is_int($times) ? $times : null,
            );
        }
        $version = $scenario['data_version'] ?? null;
        if (is_array($version) && is_string($version['fingerprint'] ?? null)) {
            $snapshot = $version['snapshot_time'] ?? null;
            $provider->setDataVersion(new DataVersion(
                $version['fingerprint'],
                is_string($snapshot) ? Time::parse($snapshot) : null,
            ));
        }
        if (is_string($scenario['profile_hash'] ?? null)) {
            $provider->setProfileHash($scenario['profile_hash']);
        }

        return $provider;
    }

    public static function fromScenarioFile(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException('Fake routing scenario file not found: ' . basename($path));
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException('Fake routing scenario is not valid JSON: ' . basename($path));
        }

        /** @var array<string,mixed> $data */
        return self::fromScenario($data);
    }

    /** @param list<LatLon> $points polyline that replaces the base between the positions */
    public function addDetour(float $fromM, float $toM, array $points, string $waytags = 'highway=track', bool $forcedByVia = true): self
    {
        if ($fromM >= $toM || count($points) < 2) {
            throw new InvalidArgumentException('A detour needs from_m < to_m and at least two points.');
        }
        $this->detours[] = ['from' => $fromM, 'to' => $toM, 'points' => $points, 'waytags' => $waytags, 'forced' => $forcedByVia];
        usort($this->detours, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        return $this;
    }

    public function addShift(float $fromM, float $toM, float $dxM, float $dyM): self
    {
        $this->shifts[] = ['from' => $fromM, 'to' => $toM, 'dx' => $dxM, 'dy' => $dyM];

        return $this;
    }

    public function addFailure(float $fromM, float $toM, ErrorClass $class, string $message = 'fake failure', ?int $times = null): self
    {
        $this->failures[] = ['from' => $fromM, 'to' => $toM, 'class' => $class, 'message' => $message, 'remaining' => $times];

        return $this;
    }

    public function setDataVersion(?DataVersion $version): self
    {
        $this->dataVersion = $version;

        return $this;
    }

    public function setProfileHash(?string $hash): self
    {
        $this->profileHash = $hash;

        return $this;
    }

    /** Removes all detours, shifts and failures: "OSM has been repaired". */
    public function reset(): self
    {
        $this->detours = [];
        $this->shifts = [];
        $this->failures = [];

        return $this;
    }

    /** @return list<RoutingRequest> every request seen so far, including failed ones */
    public function requests(): array
    {
        return $this->requests;
    }

    public function name(): string
    {
        return 'fake';
    }

    public function maxPointsPerRequest(): int
    {
        return $this->maxPoints;
    }

    public function dataVersion(BoundingBox $bbox): ?DataVersion
    {
        return $this->dataVersion;
    }

    public function profileHash(string $profile): ?string
    {
        return $this->profileHash;
    }

    public function route(RoutingRequest $request): RoutingResult
    {
        $count = count($request->points);
        if ($count < 2 || $count > $this->maxPoints) {
            throw new InvalidArgumentException('A request needs between 2 and ' . $this->maxPoints . ' points, got ' . $count . '.');
        }
        $this->requests[] = $request;

        $positions = [];
        $minPos = 0.0;
        foreach ($request->points as $index => $point) {
            $minPos = $this->snap($point, $index === 0 ? null : $minPos);
            $positions[] = $minPos;
        }
        $start = $positions[0];
        $end = $positions[$count - 1];

        $this->failIfScheduled($start, $end);

        /** @var list<array{points:list<LatLon>,waytags:string}> $parts */
        $parts = [];
        $cursor = $start;
        foreach ($this->detours as $detour) {
            if ($detour['from'] < $start || $detour['to'] > $end || $detour['from'] < $cursor) {
                continue;
            }
            if ($detour['forced'] && $this->hasPointStrictlyInside($positions, $detour['from'], $detour['to'])) {
                continue;
            }
            if ($detour['from'] > $cursor) {
                $parts[] = ['points' => $this->baseSlice($cursor, $detour['from']), 'waytags' => $this->baseWaytags];
            }
            $parts[] = ['points' => $detour['points'], 'waytags' => $detour['waytags']];
            $cursor = $detour['to'];
        }
        if ($end > $cursor || $parts === []) {
            $parts[] = ['points' => $this->baseSlice($cursor, $end), 'waytags' => $this->baseWaytags];
        }

        return $this->assemble($parts);
    }

    /**
     * @param list<array{points:list<LatLon>,waytags:string}> $parts
     */
    private function assemble(array $parts): RoutingResult
    {
        $geometry = [];
        $segments = [];
        $position = 0.0;
        foreach ($parts as $part) {
            $before = $position;
            foreach ($part['points'] as $point) {
                $last = $geometry === [] ? null : $geometry[array_key_last($geometry)];
                if ($last !== null) {
                    if ($last->equals($point)) {
                        continue;
                    }
                    $position += Haversine::distance($last, $point);
                }
                $geometry[] = $point;
            }
            if ($position > $before) {
                $segments[] = new WaySegment($before, $position, $part['waytags']);
            }
        }
        if (count($geometry) < 2) {
            // Both request points snapped to the same place: a zero-length route is still a valid answer.
            $geometry[] = $geometry[0];
        }

        return new RoutingResult($geometry, $position, $segments, $this->engineVersion, 0, 0);
    }

    private function failIfScheduled(float $start, float $end): void
    {
        foreach ($this->failures as $index => $failure) {
            if ($failure['to'] < $start || $failure['from'] > $end || $failure['remaining'] === 0) {
                continue;
            }
            if ($failure['remaining'] !== null) {
                $this->failures[$index]['remaining'] = $failure['remaining'] - 1;
            }
            throw new RoutingException($failure['message'], $failure['class']);
        }
    }

    /**
     * @param list<float> $positions
     */
    private function hasPointStrictlyInside(array $positions, float $from, float $to): bool
    {
        foreach ($positions as $position) {
            if ($position > $from + 1e-6 && $position < $to - 1e-6) {
                return true;
            }
        }

        return false;
    }

    /** Nearest base position; with $notBefore only positions at or after it are considered. */
    private function snap(LatLon $point, ?float $notBefore): float
    {
        $xy = $this->projection->toXy($point);
        $segments = $this->base->count() - 1;
        $first = $notBefore === null ? 0 : $this->base->segmentAt($notBefore);

        $bestDistance = INF;
        $bestPosition = 0.0;
        for ($i = $first; $i < $segments; $i++) {
            $hit = GeoMath::pointSegment($xy, $this->baseXy[$i], $this->baseXy[$i + 1]);
            $position = $this->base->positionOnSegment($i, $hit->t);
            if ($notBefore !== null && $position < $notBefore) {
                $position = $notBefore;
            }
            if ($hit->distance < $bestDistance - 1e-9) {
                $bestDistance = $hit->distance;
                $bestPosition = $position;
            }
        }

        return $bestPosition;
    }

    /** @return list<LatLon> base points between two positions with the scenario shifts applied */
    private function baseSlice(float $from, float $to): array
    {
        $cumulative = $this->base->cumulative();
        $count = $this->base->count();

        $items = [[$from, $this->base->pointAt($from)]];
        for ($i = $this->base->segmentAt($from) + 1; $i < $count; $i++) {
            if ($cumulative[$i] <= $from) {
                continue;
            }
            if ($cumulative[$i] >= $to) {
                break;
            }
            $items[] = [$cumulative[$i], $this->base->points[$i]];
        }
        $items[] = [$to, $this->base->pointAt($to)];

        $points = [];
        foreach ($items as [$position, $point]) {
            $points[] = $this->shifted($position, $point);
        }

        return $points;
    }

    private function shifted(float $position, LatLon $point): LatLon
    {
        foreach ($this->shifts as $shift) {
            if ($position >= $shift['from'] && $position <= $shift['to']) {
                $xy = $this->projection->toXy($point);

                return $this->projection->toLatLon(new Xy($xy->x + $shift['dx'], $xy->y + $shift['dy']));
            }
        }

        return $point;
    }

    /**
     * @param array<string,mixed> $scenario
     * @return list<array<string,mixed>>
     */
    private static function rows(array $scenario, string $key): array
    {
        $rows = $scenario[$key] ?? [];
        if (!is_array($rows)) {
            throw new InvalidArgumentException('Scenario key "' . $key . '" must be a list.');
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Scenario key "' . $key . '" must contain objects.');
            }
            /** @var array<string,mixed> $row */
            $out[] = $row;
        }

        return $out;
    }

    /** @param array<string,mixed> $row */
    private static function num(array $row, string $key): float
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Scenario value "' . $key . '" must be a number.');
        }

        return (float) $value;
    }
}
