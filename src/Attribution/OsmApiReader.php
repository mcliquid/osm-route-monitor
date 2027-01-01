<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;

/** Read-only OSM API helper (changeset batch + optional object history). */
final class OsmApiReader
{
    public function __construct(
        private readonly PoliteHttp $http,
        private readonly string $baseUrl,
        private readonly string $referer,
    ) {
    }

    /**
     * @param list<int> $ids
     * @return array<int,array{user:?string,comment:?string,created_at:?string}>
     * @throws BudgetExceeded
     * @throws CircuitOpen
     * @throws LimitReached
     * @throws NetworkException
     */
    public function changesets(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $chunks = array_chunk($ids, 100);
        $out = [];
        foreach ($chunks as $chunk) {
            $url = rtrim($this->baseUrl, '/') . '/api/0.6/changesets?changesets=' . implode(',', $chunk);
            $response = $this->http->request(
                NetPolicy::OSM_API,
                'osm_api',
                'GET',
                $url,
                ['Referer' => $this->referer],
            null,
            5,
        );
        if ($response->status !== 200) {
            throw new NetworkException('OSM API HTTP ' . $response->status);
        }
        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            return [];
        }
            $items = is_array($data['changesets'] ?? null) ? $data['changesets'] : [];
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $cs) {
                if (!is_array($cs)) {
                    continue;
                }
                $id = (int) ($cs['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $tags = is_array($cs['tags'] ?? null) ? $cs['tags'] : [];
                $out[$id] = [
                    'user' => isset($cs['user']) && is_scalar($cs['user']) ? (string) $cs['user'] : null,
                    'comment' => isset($tags['comment']) && is_scalar($tags['comment']) ? (string) $tags['comment'] : null,
                    'created_at' => isset($cs['created_at']) && is_scalar($cs['created_at']) ? (string) $cs['created_at'] : null,
                ];
            }
        }

        return $out;
    }
}