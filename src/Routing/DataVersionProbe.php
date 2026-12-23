<?php

declare(strict_types=1);

namespace App\Routing;

use App\Geo\BoundingBox;
use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Repository\HttpCacheRepository;
use App\Support\Clock;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Cheap change detection for BRouter: HEAD requests on the 5-degree .rd5 tiles that cover a bounding box,
 * plus a hash of the routing profile. Used to skip full checks when nothing changed (SPECIFICATION section 8).
 *
 * All requests use the "brouter_probe" usage bucket of the brouter provider.
 */
final class DataVersionProbe
{
    public const DATA_VERSION_TTL_S = 21600; // 6 hours
    public const PROFILE_TTL_S = 86400;      // 24 hours
    private const PROBE_TIMEOUT_S = 15;

    public function __construct(
        private readonly PoliteHttp $http,
        private readonly HttpCacheRepository $cache,
        private readonly Clock $clock,
        private readonly ?string $segmentsUrl,
        private readonly ?string $profilesUrl,
        private readonly int $snapshotLagHours,
    ) {
    }

    /**
     * Names of the 5 degree tiles intersecting the box, sorted: "E0_N35.rd5", "W5_N35.rd5", "E5_S5.rd5", ...
     * The number is the absolute value of the south-west corner (lon5 = floor(lon / 5) * 5).
     *
     * @return list<string>
     */
    public static function tilesFor(BoundingBox $bbox): array
    {
        $epsilon = 1e-9; // a box edge exactly on a tile border does not pull in the neighbouring tile
        $lonFrom = (int) floor($bbox->minLon / 5);
        $lonTo = max($lonFrom, (int) floor(($bbox->maxLon - $epsilon) / 5));
        $latFrom = (int) floor($bbox->minLat / 5);
        $latTo = max($latFrom, (int) floor(($bbox->maxLat - $epsilon) / 5));

        $tiles = [];
        for ($lon = $lonFrom; $lon <= $lonTo; $lon++) {
            for ($lat = $latFrom; $lat <= $latTo; $lat++) {
                $tiles[] = self::tileName($lon * 5, $lat * 5);
            }
        }
        sort($tiles, SORT_STRING);

        return $tiles;
    }

    public static function tileName(int $lon5, int $lat5): string
    {
        return ($lon5 >= 0 ? 'E' : 'W') . abs($lon5) . '_' . ($lat5 >= 0 ? 'N' : 'S') . abs($lat5) . '.rd5';
    }

    /**
     * @return DataVersion|null null if it cannot be determined (disabled, network problem, limit, circuit, missing header)
     * @throws BudgetExceeded when the pause does not fit into the slice (the slice ends)
     */
    public function dataVersion(BoundingBox $bbox): ?DataVersion
    {
        if ($this->segmentsUrl === null) {
            return null;
        }
        $tiles = self::tilesFor($bbox);
        $cacheKey = 'dataversion:' . implode(',', $tiles);
        $now = $this->clock->now();

        $cached = $this->cache->get($cacheKey, $now);
        if ($cached !== null) {
            return $this->decode($cached);
        }

        $stamps = [];
        foreach ($tiles as $tile) {
            $stamp = $this->tileLastModified($tile);
            if ($stamp === null) {
                return null;
            }
            $stamps[$tile] = $stamp;
        }

        $parts = [];
        foreach ($stamps as $tile => $stamp) {
            $parts[] = $tile . '@' . Time::iso($stamp);
        }
        sort($parts, SORT_STRING);
        $oldest = min($stamps);
        $version = new DataVersion(
            implode(',', $parts),
            $oldest->modify('-' . $this->snapshotLagHours . ' hours'),
        );
        $this->cache->put($cacheKey, 'dataversion', $this->encode($version), $now, self::DATA_VERSION_TTL_S);

        return $version;
    }

    public function profileHash(string $profile): ?string
    {
        if ($this->profilesUrl === null || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $profile) !== 1) {
            return null;
        }
        $cacheKey = 'profile:' . $profile;
        $now = $this->clock->now();

        $cached = $this->cache->get($cacheKey, $now);
        if ($cached !== null) {
            return $cached === '' ? null : $cached;
        }

        try {
            $response = $this->http->request(
                NetPolicy::BROUTER,
                'brouter_probe',
                'GET',
                rtrim($this->profilesUrl, '/') . '/' . $profile . '.brf',
                [],
                null,
                self::PROBE_TIMEOUT_S,
            );
        } catch (NetworkException | LimitReached | CircuitOpen) {
            return null;
        }

        if ($response->status === 404) {
            // "No such profile": a stable answer, cached as the empty string.
            $this->cache->put($cacheKey, 'profile', '', $now, self::PROFILE_TTL_S);

            return null;
        }
        if ($response->status !== 200 || $response->body === '') {
            return null;
        }
        $hash = hash('sha256', $response->body);
        $this->cache->put($cacheKey, 'profile', $hash, $now, self::PROFILE_TTL_S);

        return $hash;
    }

    private function tileLastModified(string $tile): ?DateTimeImmutable
    {
        try {
            $response = $this->http->request(
                NetPolicy::BROUTER,
                'brouter_probe',
                'HEAD',
                rtrim((string) $this->segmentsUrl, '/') . '/' . $tile,
                [],
                null,
                self::PROBE_TIMEOUT_S,
            );
        } catch (NetworkException | LimitReached | CircuitOpen) {
            return null;
        }

        $header = $response->header('last-modified');
        if ($response->status !== 200 || $header === null) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', trim($header), new DateTimeZone('UTC'));
        if ($parsed === false) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }

        return $parsed;
    }

    private function encode(DataVersion $version): string
    {
        return json_encode([
            'fingerprint' => $version->fingerprint,
            'snapshot' => $version->snapshotTime === null ? null : Time::iso($version->snapshotTime),
        ], JSON_THROW_ON_ERROR);
    }

    private function decode(string $json): ?DataVersion
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_string($data['fingerprint'] ?? null)) {
            return null;
        }
        $snapshot = $data['snapshot'] ?? null;

        return new DataVersion($data['fingerprint'], is_string($snapshot) ? Time::parse($snapshot) : null);
    }
}
